<?php

namespace Tests\Feature\Billing;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\PatientCategory;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\ServiceItem;
use App\Models\ServiceItemPrice;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A9.1 + A9.4 — the billing catalogue foundation. A9.1: service items
 *  ride the shared master; `billing_trigger` is unique-per-company
 *  (one armed item per auto-charge event, B9.2). A9.4: effective-dated
 *  tariffs land pending; a DIFFERENT user approves (M-6/Z-4, denied
 *  audited, A9.4S override); approval supersedes the older approved row
 *  in the SAME scope only — a category row never kills the generic. */
class ServiceCatalogueTest extends TestCase
{
    use RefreshDatabase;

    protected function makeUser(): User
    {
        $company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $branch = Branch::factory()->create(['company_id' => $company->id]);

        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $user->forceFill(['company_id' => $company->id, 'branch_id' => $branch->id])->save();

        return $user;
    }

    protected function colleague(User $like): User
    {
        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $user->forceFill(['company_id' => $like->company_id, 'branch_id' => $like->branch_id])->save();

        return $user;
    }

    protected function grant(User $user, array $grants): Role
    {
        $role = new Role;
        $role->forceFill([
            'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => 'facility',
            'company_id' => $user->company_id,
        ]);
        $role->save();

        foreach ($grants as $pageKey => $caps) {
            RolePermission::create(array_merge(
                ['role_id' => $role->id, 'page_key' => $pageKey],
                collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                    ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
            ));
        }

        $user->forceFill(['primary_role_id' => $role->id])->save();

        return $role;
    }

    protected function item(User $user, array $attrs = []): ServiceItem
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return ServiceItem::create(array_merge([
            'code' => 'S'.fake()->unique()->numberBetween(100, 999),
            'name' => 'Dressing change',
            'description' => null, 'display_order' => 0, 'active' => true,
        ], $attrs));
    }

    // ---------------- A9.1 — catalogue ----------------

    /** The one-armed-item-per-trigger rule (B9.2 needs a deterministic
     *  pick — two armed 'registration' items can't coexist). */
    public function test_only_one_item_may_carry_each_billing_trigger(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A9.1' => ['view', 'create', 'edit']]);
        $this->item($user, ['billing_trigger' => 'registration']);

        TenantContext::set($user->company_id, $user->branch_id);
        $this->actingAs($user)->post('/masters/service-items', [
            'code' => 'S900', 'name' => 'Another reg fee',
            'billing_trigger' => 'registration',
        ])->assertSessionHasErrors('billing_trigger');

        // A different trigger on another item is fine.
        $this->actingAs($user)->post('/masters/service-items', [
            'code' => 'S901', 'name' => 'Consult fee',
            'billing_trigger' => 'consult',
        ])->assertRedirect();

        $this->assertEquals(1, ServiceItem::where('billing_trigger', 'registration')->count());
        $this->assertEquals(1, ServiceItem::where('billing_trigger', 'consult')->count());
    }

    /** Master CRUD rides the shared controller — store + audit. */
    public function test_service_item_store_creates_and_audits(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A9.1' => ['view', 'create']]);

        $this->actingAs($user)->post('/masters/service-items', [
            'code' => 'SV1', 'name' => 'Nurse review', 'billing_trigger' => null,
        ])->assertRedirect();

        $this->assertDatabaseHas('service_items', ['code' => 'SV1', 'name' => 'Nurse review']);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'module' => 'masters', 'page_key' => 'A9.1',
        ]);
    }

    public function test_service_item_requires_permission(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A9.1' => ['view']]);

        $this->actingAs($user)->post('/masters/service-items', [
            'code' => 'SV2', 'name' => 'Nope',
        ])->assertForbidden();
    }

    // ---------------- A9.4 — tariffs ----------------

    /** A created tariff is pending — it never resolves for billing. */
    public function test_new_tariff_is_pending_and_unresolved(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A9.4' => ['view', 'create']]);
        $item = $this->item($user);

        TenantContext::set($user->company_id, $user->branch_id);
        $this->actingAs($user)->post('/billing/service-prices', [
            'service_item_id' => $item->id,
            'patient_category_id' => null,
            'price' => 150, 'effective_from' => today()->toDateString(),
        ])->assertRedirect();

        $price = ServiceItemPrice::sole();
        $this->assertEquals('pending', $price->status);
        $this->assertNull(ServiceItemPrice::resolve($item->id, null));
    }

    /** Z-4: the creator can't self-approve — denied audited. */
    public function test_self_approval_is_refused_and_audited(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A9.4' => ['view', 'create', 'approve']]);
        $item = $this->item($user);

        TenantContext::set($user->company_id, $user->branch_id);
        \Illuminate\Support\Facades\Auth::login($user);
        $price = ServiceItemPrice::create([
            'service_item_id' => $item->id, 'price' => 150,
            'effective_from' => today(), 'status' => 'pending',
        ]);

        $this->actingAs($user)
            ->post("/billing/service-prices/{$price->id}/approve")
            ->assertRedirect();

        $this->assertEquals('pending', $price->fresh()->status);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'module' => 'billing', 'page_key' => 'A9.4',
        ]);
    }

    /** A9.4S — the override lets a small team self-approve. */
    public function test_self_approval_override_key(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A9.4' => ['view', 'create', 'approve'], 'A9.4S' => ['approve']]);
        $item = $this->item($user);

        TenantContext::set($user->company_id, $user->branch_id);
        \Illuminate\Support\Facades\Auth::login($user);
        $price = ServiceItemPrice::create([
            'service_item_id' => $item->id, 'price' => 150,
            'effective_from' => today(), 'status' => 'pending',
        ]);

        $this->actingAs($user)
            ->post("/billing/service-prices/{$price->id}/approve")
            ->assertRedirect();

        $this->assertEquals('approved', $price->fresh()->status);
        $this->assertNotNull(ServiceItemPrice::resolve($item->id, null));
    }

    /** Approval supersedes the older approved row in the SAME scope —
     *  a category tariff never supersedes the generic fallback. */
    public function test_approval_supersedes_within_scope_only(): void
    {
        $user = $this->makeUser();
        $approver = $this->colleague($user);
        $this->grant($approver, ['A9.4' => ['view', 'approve']]);
        $item = $this->item($user);
        $category = PatientCategory::factory()->create(['company_id' => $user->company_id]);

        TenantContext::set($user->company_id, $user->branch_id);
        \Illuminate\Support\Facades\Auth::login($user);
        $genericOld = ServiceItemPrice::create([
            'service_item_id' => $item->id, 'price' => 100,
            'effective_from' => today()->subMonth(), 'status' => 'approved',
            'approved_by' => $user->id, 'approved_at' => now(),
        ]);
        $categoryApproved = ServiceItemPrice::create([
            'service_item_id' => $item->id, 'patient_category_id' => $category->id,
            'price' => 200, 'effective_from' => today()->subMonth(),
            'status' => 'approved', 'approved_by' => $user->id, 'approved_at' => now(),
        ]);
        $genericNew = ServiceItemPrice::create([
            'service_item_id' => $item->id, 'price' => 120,
            'effective_from' => today(), 'status' => 'pending',
        ]);

        $this->actingAs($approver)
            ->post("/billing/service-prices/{$genericNew->id}/approve")
            ->assertRedirect();

        $this->assertEquals('superseded', $genericOld->fresh()->status);
        // The category row is untouched — different scope.
        $this->assertEquals('approved', $categoryApproved->fresh()->status);
        // Resolution: generic now 120; category still 200.
        $this->assertEquals(120.0, ServiceItemPrice::resolve($item->id, null)->price);
        $this->assertEquals(200.0, ServiceItemPrice::resolve($item->id, $category->id)->price);
    }

    /** Approved history is never deleted (D-7) — only pending rows go. */
    public function test_destroy_only_pending_rows(): void
    {
        $user = $this->makeUser();
        $approver = $this->colleague($user);
        $this->grant($approver, ['A9.4' => ['view', 'void']]);
        $item = $this->item($user);

        TenantContext::set($user->company_id, $user->branch_id);
        \Illuminate\Support\Facades\Auth::login($user);
        $pending = ServiceItemPrice::create([
            'service_item_id' => $item->id, 'price' => 100,
            'effective_from' => today(), 'status' => 'pending',
        ]);
        $approved = ServiceItemPrice::create([
            'service_item_id' => $item->id, 'price' => 90,
            'effective_from' => today(), 'status' => 'approved',
            'approved_by' => $user->id, 'approved_at' => now(),
        ]);

        $this->actingAs($approver)->delete("/billing/service-prices/{$approved->id}")->assertRedirect();
        $this->assertNull(ServiceItemPrice::withTrashed()->find($approved->id)->deleted_at);

        $this->actingAs($approver)->delete("/billing/service-prices/{$pending->id}")->assertRedirect();
        $this->assertNotNull(ServiceItemPrice::withTrashed()->find($pending->id)->deleted_at);
    }
}
