<?php

namespace Tests\Feature\Procurement;

use App\Mail\PurchaseOrderMail;
use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Drug;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ProcurementService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** B10.2 print/email — F-9 print counting (COPY on reprints), the
 *  supplier email send (stamps emailed_to/at, audited U-2), status
 *  gating (only post-approval docs go out) and per-verb caps. */
class PoPrintEmailTest extends TestCase
{
    use RefreshDatabase;

    protected ProcurementService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = app(ProcurementService::class);
    }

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

    protected function store(User $user): Store
    {
        $store = Store::factory()->create([
            'store_type' => 'pharmacy', 'active' => true, 'allow_negative' => false,
        ]);
        $store->forceFill(['company_id' => $user->company_id])->save();
        $store->assignedUsers()->syncWithoutDetaching([$user->id]);

        return $store;
    }

    protected function supplier(User $user, ?string $email = 'sup@example.com'): Supplier
    {
        $supplier = new Supplier;
        $supplier->forceFill([
            'company_id' => $user->company_id,
            'code' => 'SUP'.fake()->unique()->numberBetween(100, 999),
            'name' => 'Acme Meds '.fake()->unique()->numberBetween(100, 999),
            'email' => $email,
            'active' => true,
        ]);
        $supplier->save();

        return $supplier;
    }

    protected function drug(User $user): Drug
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
    }

    /** Approved PO (approved → mailable) or stopped at $stop status. */
    protected function approvedPo(User $user, Store $store, Supplier $supplier, Drug $drug, string $stop = 'approved'): PurchaseOrder
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $po = $this->svc->createOrder($store, $supplier,
            [['drug_id' => $drug->id, 'quantity' => 10, 'unit_price' => 5]],
            null, null, null, $user);
        if ($stop === 'draft') {
            return $po;
        }
        $this->svc->submitOrder($po, $user);
        if ($stop === 'pending_approval') {
            return $po->fresh();
        }
        $this->svc->approveOrder($po, $this->colleague($user));

        return $po->fresh();
    }

    // ---------------------------------------------------------------

    public function test_print_counts_renders_and_marks_copies(): void
    {
        $buyer = $this->makeUser();
        $this->grant($buyer, ['B10.2' => ['view', 'create', 'edit']]);
        $store = $this->store($buyer);
        $supplier = $this->supplier($buyer);
        $drug = $this->drug($buyer);
        $po = $this->approvedPo($buyer, $store, $supplier, $drug);

        $this->actingAs($buyer)->get("/procurement/orders/{$po->id}/print")
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Procurement/OrderPrint')
                ->where('copy', false)->has('items', 1));

        $this->actingAs($buyer)->get("/procurement/orders/{$po->id}/print")
            ->assertOk()
            ->assertInertia(fn ($p) => $p->where('copy', true));

        $this->assertSame(2, $po->fresh()->printed_count);
        $this->assertSame(2, AuditEntry::where('action', 'print')
            ->where('page_key', 'B10.2')->count());
    }

    public function test_print_requires_view_capability(): void
    {
        $buyer = $this->makeUser();
        $this->grant($buyer, ['B10.2' => ['view', 'create']]);
        $stranger = $this->colleague($buyer);
        $this->grant($stranger, ['B10.1' => ['view']]); // no B10.2
        $store = $this->store($buyer);
        $po = $this->approvedPo($buyer, $store, $this->supplier($buyer), $this->drug($buyer));

        $this->actingAs($stranger)->get("/procurement/orders/{$po->id}/print")
            ->assertForbidden();
    }

    public function test_email_sends_to_supplier_and_stamps_the_po(): void
    {
        Mail::fake();
        $buyer = $this->makeUser();
        $this->grant($buyer, ['B10.2' => ['view', 'create', 'edit']]);
        $store = $this->store($buyer);
        $supplier = $this->supplier($buyer, 'orders@acme.test');
        $po = $this->approvedPo($buyer, $store, $supplier, $this->drug($buyer));

        $this->actingAs($buyer)->post("/procurement/orders/{$po->id}/email", [
            'note' => 'Please confirm delivery date.',
        ])->assertRedirect();

        Mail::assertSent(PurchaseOrderMail::class,
            fn ($m) => $m->hasTo('orders@acme.test') && $m->order->id === $po->id);

        $po = $po->fresh();
        $this->assertSame('orders@acme.test', $po->emailed_to);
        $this->assertNotNull($po->emailed_at);
        $this->assertTrue(AuditEntry::where('action', 'email')
            ->where('page_key', 'B10.2')->exists());
    }

    public function test_email_explicit_recipient_overrides_supplier(): void
    {
        Mail::fake();
        $buyer = $this->makeUser();
        $this->grant($buyer, ['B10.2' => ['create', 'edit']]);
        $store = $this->store($buyer);
        $supplier = $this->supplier($buyer, 'onfile@acme.test');
        $po = $this->approvedPo($buyer, $store, $supplier, $this->drug($buyer));

        $this->actingAs($buyer)->post("/procurement/orders/{$po->id}/email", [
            'to' => 'other@acme.test',
        ])->assertRedirect();

        Mail::assertSent(PurchaseOrderMail::class, fn ($m) => $m->hasTo('other@acme.test'));
        $this->assertSame('other@acme.test', $po->fresh()->emailed_to);
    }

    public function test_email_rejects_non_mailable_statuses(): void
    {
        Mail::fake();
        $buyer = $this->makeUser();
        $this->grant($buyer, ['B10.2' => ['create', 'edit']]);
        $store = $this->store($buyer);
        $supplier = $this->supplier($buyer);
        $drug = $this->drug($buyer);

        foreach (['draft', 'pending_approval'] as $stop) {
            $po = $this->approvedPo($buyer, $store, $supplier, $drug, $stop);
            $this->actingAs($buyer)->post("/procurement/orders/{$po->id}/email", [])
                ->assertSessionHasErrors('status');
        }
        Mail::assertNothingSent();
    }

    public function test_email_requires_recipient_when_supplier_has_none(): void
    {
        Mail::fake();
        $buyer = $this->makeUser();
        $this->grant($buyer, ['B10.2' => ['create', 'edit']]);
        $store = $this->store($buyer);
        $supplier = $this->supplier($buyer, null); // no email on file
        $po = $this->approvedPo($buyer, $store, $supplier, $this->drug($buyer));

        $this->actingAs($buyer)->post("/procurement/orders/{$po->id}/email", [])
            ->assertSessionHasErrors('to');
        Mail::assertNothingSent();
    }

    public function test_email_validates_recipient_format(): void
    {
        Mail::fake();
        $buyer = $this->makeUser();
        $this->grant($buyer, ['B10.2' => ['create', 'edit']]);
        $store = $this->store($buyer);
        $po = $this->approvedPo($buyer, $store, $this->supplier($buyer), $this->drug($buyer));

        $this->actingAs($buyer)->post("/procurement/orders/{$po->id}/email", [
            'to' => 'not-an-email',
        ])->assertSessionHasErrors('to');
        Mail::assertNothingSent();
    }

    public function test_email_requires_edit_capability(): void
    {
        Mail::fake();
        $buyer = $this->makeUser();
        $this->grant($buyer, ['B10.2' => ['view', 'create', 'edit']]);
        $viewer = $this->colleague($buyer);
        $this->grant($viewer, ['B10.2' => ['view']]); // view only
        $store = $this->store($buyer);
        $po = $this->approvedPo($buyer, $store, $this->supplier($buyer), $this->drug($buyer));

        $this->actingAs($viewer)->post("/procurement/orders/{$po->id}/email", [])
            ->assertForbidden();
        Mail::assertNothingSent();
    }

    public function test_email_respects_tenant_scope(): void
    {
        Mail::fake();
        $buyer = $this->makeUser();
        $this->grant($buyer, ['B10.2' => ['view', 'create', 'edit']]);
        $store = $this->store($buyer);
        $po = $this->approvedPo($buyer, $store, $this->supplier($buyer), $this->drug($buyer));

        // another tenant's user can't reach the doc even knowing its id
        $outsider = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $otherCo = Company::firstOrCreate(['code' => 'OTHER'], ['name' => 'Other Co', 'is_active' => true]);
        $otherBranch = Branch::factory()->create(['company_id' => $otherCo->id]);
        $outsider->forceFill(['company_id' => $otherCo->id, 'branch_id' => $otherBranch->id])->save();
        $this->grant($outsider, ['B10.2' => ['view', 'edit']]);

        $this->actingAs($outsider)->get("/procurement/orders/{$po->id}/print")->assertNotFound();
        $this->actingAs($outsider)->post("/procurement/orders/{$po->id}/email", [])->assertNotFound();
        Mail::assertNothingSent();
    }
}
