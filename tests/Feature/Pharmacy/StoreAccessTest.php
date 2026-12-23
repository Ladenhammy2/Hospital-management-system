<?php

namespace Tests\Feature\Pharmacy;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Drug;
use App\Models\PharmacyStockMovement;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\StockAdjustmentReason;
use App\Models\Store;
use App\Models\User;
use App\Services\PharmacyStockService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** I-9 (strict) — a stock user may act ONLY on assigned stores:
 *  resolution is per-user, every write path re-verifies membership in
 *  the service layer, denials audit, and assignment changes are a
 *  Z-6 audited privilege change through A1.1. */
class StoreAccessTest extends TestCase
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

    protected function pharmacyStore(User $user, bool $assign = true): Store
    {
        $store = Store::factory()->create([
            'company_id' => $user->company_id,
            'store_type' => 'pharmacy',
            'active' => true,
            'allow_negative' => false,
        ]);
        if ($assign) {
            $store->assignedUsers()->syncWithoutDetaching([$user->id]);
        }

        return $store;
    }

    // ---------------- resolution ----------------

    /** pharmacyForUser resolves the assigned store; unassigned users
     *  get NULL even though the branch HAS a pharmacy store — strict,
     *  no fallback. */
    public function test_resolution_is_per_user_assignment(): void
    {
        $user = $this->makeUser();
        $assigned = $this->pharmacyStore($user);
        $unassignedUser = $this->colleague($user);

        $this->assertSame($assigned->id, Store::pharmacyForUser($user)->id);
        $this->assertNull(Store::pharmacyForUser($unassignedUser));
        // The store itself exists — only the assignment differs.
        $this->assertNotNull(Store::pharmacyForBranch($user->branch_id));
    }

    // ---------------- write guards ----------------

    /** receive/move/postLocked/setQuarantined all refuse an
     *  unassigned actor; the denial audits (entry-point checks run
     *  outside the transaction so the trail survives). */
    public function test_unassigned_user_is_denied_on_every_write_path(): void
    {
        $user = $this->makeUser();
        $store = $this->pharmacyStore($user, assign: false);
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        TenantContext::set($user->company_id, $user->branch_id);
        $svc = app(PharmacyStockService::class);

        // receive — public entry, audits the denial.
        try {
            $svc->receive($store, $drug, ['quantity' => 5, 'batch_no' => 'B1'], $user);
            $this->fail('receive must deny unassigned users');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('store', $e->errors());
        }
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B8.6']);

        // move — same denial, same audit.
        try {
            $svc->move($store, $drug, 'issue', 1, [], $user);
            $this->fail('move must deny unassigned users');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('store', $e->errors());
        }
    }

    /** postLocked is the invariant — direct callers can't bypass by
     *  skipping the public wrappers. */
    public function test_post_locked_itself_enforces_membership(): void
    {
        $user = $this->makeUser();
        $store = $this->pharmacyStore($user, assign: false);
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        TenantContext::set($user->company_id, $user->branch_id);

        $this->expectException(ValidationException::class);
        app(PharmacyStockService::class)->postLocked($store, $drug, 'issue', 1, $user, []);
    }

    /** The quarantine toggle is a store action too. */
    public function test_quarantine_respects_assignment(): void
    {
        $user = $this->makeUser();
        $store = $this->pharmacyStore($user);
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        TenantContext::set($user->company_id, $user->branch_id);
        $svc = app(PharmacyStockService::class);

        $svc->receive($store, $drug, ['quantity' => 5, 'batch_no' => 'B1'], $user);
        $batch = \App\Models\PharmacyBatch::where('store_id', $store->id)->sole();

        $outsider = $this->colleague($user);
        try {
            $svc->setQuarantined($batch, true, null, $outsider);
            $this->fail('setQuarantined must deny unassigned users');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('store', $e->errors());
        }

        // Assigned actor passes.
        $svc->setQuarantined($batch, true, 'check', $user);
        $this->assertTrue($batch->fresh()->quarantined);
    }

    // ---------------- HTTP surface ----------------

    /** A branch WITH a store but no assignment → 403 I-9; a branch
     *  with NO store at all → 409 configuration error. */
    public function test_http_403_unassigned_vs_409_unconfigured(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B8.6' => ['view', 'create']]);
        $this->pharmacyStore($user, assign: false); // exists, not assigned

        $this->actingAs($user)->get('/pharmacy/stock')->assertForbidden();

        // A company with no pharmacy store at all → 409.
        $otherCo = Company::create(['code' => 'OTHER', 'name' => 'Other Co', 'is_active' => true]);
        $otherBranch = Branch::factory()->create(['company_id' => $otherCo->id]);
        $bare = User::factory()->create(['status' => 'active']);
        $bare->forceFill(['company_id' => $otherCo->id, 'branch_id' => $otherBranch->id])->save();
        $this->grant($bare, ['B8.6' => ['view', 'create']]);
        $this->actingAs($bare)->get('/pharmacy/stock')->assertStatus(409);
    }

    /** Two users, two stores — each acts only on their own; the other
     *  store's writes are denied even inside the same branch. */
    public function test_per_store_isolation(): void
    {
        $a = $this->makeUser();
        $b = $this->colleague($a);
        $storeA = $this->pharmacyStore($a);            // assigned to A only
        $storeB = Store::factory()->create([            // assigned to B only
            'company_id' => $a->company_id, 'store_type' => 'pharmacy',
            'active' => true, 'allow_negative' => false,
        ]);
        $storeB->assignedUsers()->syncWithoutDetaching([$b->id]);

        $drug = Drug::factory()->create(['company_id' => $a->company_id, 'active' => true]);
        TenantContext::set($a->company_id, $a->branch_id);
        $svc = app(PharmacyStockService::class);

        // A writes to storeA — fine.
        $svc->receive($storeA, $drug, ['quantity' => 5, 'batch_no' => 'B1'], $a);

        // A writes to storeB — denied.
        $this->expectException(ValidationException::class);
        $svc->receive($storeB, $drug, ['quantity' => 5, 'batch_no' => 'B1'], $a);
    }

    // ---------------- assignment admin ----------------

    /** A1.1 update syncs store_ids; the Z-6 audit carries old→new. */
    public function test_user_update_syncs_store_assignment_with_audit(): void
    {
        $admin = $this->makeUser();
        $role = $this->grant($admin, ['A1.1' => ['view', 'edit']]);
        $target = $this->colleague($admin);
        $store = $this->pharmacyStore($target, assign: false);
        $otherStore = Store::factory()->create(['company_id' => $admin->company_id]);

        $this->actingAs($admin)->put("/users/{$target->id}", [
            'name' => $target->name,
            'username' => 'target'.fake()->unique()->numberBetween(10000, 99999),
            'email' => $target->email,
            'primary_role_id' => $role->id,
            'branch_id' => $admin->branch_id,
            'store_ids' => [$store->id],
            'status' => 'active',
        ])->assertRedirect();

        $this->assertSame([$store->id], $target->fresh()->assignedStores->pluck('id')->all());

        $entry = AuditEntry::where('action', 'update')->where('record_id', $target->id)
            ->orderByDesc('id')->first();
        $this->assertSame([$store->id], $entry->new_values['store_ids'] ?? null);
    }

    /** Z-7 — a store id outside the actor's company can't be smuggled
     *  into store_ids (exists rule is company-scoped). */
    public function test_cross_company_store_id_is_rejected(): void
    {
        $admin = $this->makeUser();
        $role = $this->grant($admin, ['A1.1' => ['view', 'edit']]);
        $target = $this->colleague($admin);

        // A truly foreign company + user + store (makeUser always TEST).
        $otherCo = Company::create(['code' => 'OTHER', 'name' => 'Other Co', 'is_active' => true]);
        $foreignStore = Store::factory()->create();
        $foreignStore->forceFill(['company_id' => $otherCo->id])->save();

        $this->actingAs($admin)->put("/users/{$target->id}", [
            'name' => $target->name,
            'username' => 'target'.fake()->unique()->numberBetween(10000, 99999),
            'email' => $target->email,
            'primary_role_id' => $role->id,
            'branch_id' => $admin->branch_id,
            'store_ids' => [$foreignStore->id],
            'status' => 'active',
        ])->assertSessionHasErrors('store_ids.0');

        $this->assertSame([], $target->fresh()->assignedStores->pluck('id')->all());
    }

    /** The movement ledger takes an optional from/to window on the
     *  movement timestamp — unset shows the latest 150. */
    public function test_movement_ledger_honours_a_date_range(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B8.6' => ['view', 'create']]);
        $store = $this->pharmacyStore($user);
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        TenantContext::set($user->company_id, $user->branch_id);
        app(PharmacyStockService::class)->receive($store, $drug,
            ['quantity' => 5, 'batch_no' => 'B1'], $user);
        $mov = PharmacyStockMovement::where('drug_id', $drug->id)->firstOrFail();
        $mov->created_at = now()->subDays(6);
        $mov->save();

        $from = now()->subDays(7)->toDateString();
        $to = now()->subDays(5)->toDateString();

        $this->actingAs($user)->get('/pharmacy/stock')
            ->assertInertia(fn ($p) => $p->has('movements', 1));
        $this->actingAs($user)->get('/pharmacy/stock?from='.now()->toDateString())
            ->assertInertia(fn ($p) => $p->has('movements', 0));
        $this->actingAs($user)->get("/pharmacy/stock?from={$from}&to={$to}")
            ->assertInertia(fn ($p) => $p->has('movements', 1)->where('filters.from', $from));
    }
}
