<?php

namespace Tests\Feature\Inventory;

use App\Models\Branch;
use App\Models\Company;
use App\Models\ControlledDrugRegister;
use App\Models\Drug;
use App\Models\PharmacyBatch;
use App\Models\PharmacyStockMovement;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\StockAdjustmentReason;
use App\Models\StockTake;
use App\Models\StockTakeItem;
use App\Models\Store;
use App\Models\User;
use App\Services\PharmacyStockService;
use App\Services\StockTakeService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** B10.10 — the stock-take battery: snapshot, counting, submit
 *  variance stamping, Z-4 approval (counter ≠ approver + B10.10S),
 *  variance legs posting to the ledger with provenance, found stock,
 *  the one-active-take guard, I-9 scoping, and per-verb gating. */
class StockTakeTest extends TestCase
{
    use RefreshDatabase;

    protected StockTakeService $svc;
    protected PharmacyStockService $stock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = app(StockTakeService::class);
        $this->stock = app(PharmacyStockService::class);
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

    /** The branch's store with the actor attached (I-9). */
    protected function store(User $user): Store
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $store = Store::factory()->create([
            'company_id' => $user->company_id,
            'store_type' => 'pharmacy',
            'active' => true,
            'allow_negative' => false,
        ]);
        $store->assignedUsers()->syncWithoutDetaching([$user->id]);

        return $store;
    }

    /** Receive $qty of $drug into $store's batch B1 (I-2 seed). */
    protected function stock(User $user, Store $store, Drug $drug, float $qty, string $batchNo = 'B1'): PharmacyBatch
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $this->stock->receive($store, $drug, [
            'quantity' => $qty, 'batch_no' => $batchNo,
            'expires_at' => now()->addYear()->toDateString(),
        ], $user);

        return PharmacyBatch::where('store_id', $store->id)->where('drug_id', $drug->id)
            ->where('batch_no', $batchNo)->firstOrFail();
    }

    protected function drug(User $user, array $over = []): Drug
    {
        return Drug::factory()->create(array_merge(
            ['company_id' => $user->company_id, 'active' => true], $over));
    }

    protected function reason(): StockAdjustmentReason
    {
        return StockAdjustmentReason::firstOrCreate(
            ['name' => 'Physical count variance'],
            ['code' => 'COUNT', 'active' => true]);
    }

    // ---------------- create + snapshot ----------------

    public function test_create_snapshots_live_batches(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $drug = $this->drug($user);
        $drug2 = $this->drug($user);
        $this->stock($user, $store, $drug, 10, 'B1');
        $this->stock($user, $store, $drug, 5, 'B2');
        $this->stock($user, $store, $drug2, 7, 'B9');

        $take = $this->svc->createTake($store, 'Monthly', $user);

        $this->assertStringStartsWith('STK', $take->take_number);
        $this->assertSame('open', $take->status);
        $this->assertSame(3, $take->items()->count());
        $this->assertSame(10.0, (float) $take->items()->where('batch_no', 'B1')->first()->system_qty);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B10.10', 'record_id' => $take->id,
        ]);
    }

    public function test_one_active_take_per_store(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $this->svc->createTake($store, null, $user);

        try {
            $this->svc->createTake($store, null, $user);
            $this->fail('expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('store', $e->errors());
        }

        // After cancelling, a new take can open.
        $this->svc->cancelTake(StockTake::sole(), 'Abort — recount next week', $user);
        $this->svc->createTake($store, null, $user);
        $this->assertSame(2, StockTake::count());
    }

    public function test_unassigned_user_cannot_create(): void
    {
        $user = $this->makeUser();
        $outsider = $this->colleague($user);
        $store = $this->store($user); // only $user assigned

        try {
            $this->svc->createTake($store, null, $outsider);
            $this->fail('expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('store', $e->errors());
        }
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'page_key' => 'B10.10',
        ]);
    }

    // ---------------- counting + submit ----------------

    public function test_submit_stamps_variance_and_requires_full_count(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $drug = $this->drug($user);
        $this->stock($user, $store, $drug, 10);
        $take = $this->svc->createTake($store, null, $user);
        $item = $take->items()->sole();

        // Uncounted → can't submit.
        try {
            $this->svc->submitTake($take, $this->reason()->id, $user);
            $this->fail('expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines', $e->errors());
        }

        // Negative count rejected.
        try {
            $this->svc->recordCounts($take->fresh(), [$item->id => -1], [], $user);
            $this->fail('expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines', $e->errors());
        }

        $this->svc->recordCounts($take->fresh(), [$item->id => 7], [], $user);
        $submitted = $this->svc->submitTake($take->fresh(), $this->reason()->id, $user);

        $this->assertSame('submitted', $submitted->status);
        $this->assertSame(-3.0, (float) $item->fresh()->variance_qty);
        $this->assertSame($user->id, $submitted->submitted_by);
        // Nothing posted yet — the ledger is untouched until approval.
        $this->assertSame(10.0, $this->stock->balanceFor($store, $drug));
    }

    public function test_counts_and_submit_rejected_outside_open(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $this->stock($user, $store, $this->drug($user), 10);
        $take = $this->svc->createTake($store, null, $user);
        $item = $take->items()->sole();
        $reason = $this->reason();

        $this->svc->recordCounts($take->fresh(), [$item->id => 10], [], $user);
        $this->svc->submitTake($take->fresh(), $reason->id, $user);

        $this->expectException(ValidationException::class);
        $this->svc->recordCounts($take->fresh(), [$item->id => 5], [], $user);
    }

    // ---------------- approval + variance posting ----------------

    public function test_approval_posts_variance_legs(): void
    {
        $counter = $this->makeUser();
        $approver = $this->colleague($counter);
        $store = $this->store($counter);
        $store->assignedUsers()->syncWithoutDetaching([$approver->id]);

        $short = $this->drug($counter);
        $surplus = $this->drug($counter);
        $balanced = $this->drug($counter);
        $this->stock($counter, $store, $short, 10, 'S1');
        $this->stock($counter, $store, $surplus, 10, 'P1');
        $this->stock($counter, $store, $balanced, 10, 'OK');

        $take = $this->svc->createTake($store, null, $counter);
        $items = $take->items()->get()->keyBy('batch_no');
        $reason = $this->reason();

        $this->svc->recordCounts($take->fresh(), [
            $items['S1']->id => 8,   // −2 shortage
            $items['P1']->id => 12,  // +2 surplus
            $items['OK']->id => 10,  // balanced
        ], [], $counter);
        $this->svc->submitTake($take->fresh(), $reason->id, $counter);

        $approved = $this->svc->approveTake($take->fresh(), $approver);

        $this->assertSame('approved', $approved->status);
        $this->assertSame($approver->id, $approved->approved_by);

        // Ledger — shortage −2, surplus +2, balanced untouched.
        $this->assertSame(8.0, $this->stock->balanceFor($store, $short));
        $this->assertSame(12.0, $this->stock->balanceFor($store, $surplus));
        $this->assertSame(10.0, $this->stock->balanceFor($store, $balanced));

        // Only two adjustment movements, both provenance-tagged (I-7).
        $legs = PharmacyStockMovement::where('type', 'adjustment')->get();
        $this->assertCount(2, $legs);
        $this->assertTrue($legs->every(fn ($m) => $m->source_type === 'stock_take_item'));
        $this->assertTrue($legs->every(fn ($m) => $m->adjustment_reason_id === $reason->id));
        $this->assertSame(0, $legs->where('quantity', 0)->count());

        $this->assertTrue($take->items()->get()->every(fn ($i) => $i->posted));
    }

    public function test_counter_cannot_approve_own_take(): void
    {
        $counter = $this->makeUser();
        $store = $this->store($counter);
        $this->stock($counter, $store, $this->drug($counter), 10);
        $take = $this->svc->createTake($store, null, $counter);
        $item = $take->items()->sole();

        $this->svc->recordCounts($take->fresh(), [$item->id => 10], [], $counter);
        $this->svc->submitTake($take->fresh(), $this->reason()->id, $counter);

        try {
            $this->svc->approveTake($take->fresh(), $counter);
            $this->fail('expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('approval', $e->errors());
        }
        $this->assertSame('submitted', $take->fresh()->status);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'page_key' => 'B10.10', 'record_id' => $take->id,
        ]);
    }

    public function test_self_approval_with_override_capability(): void
    {
        $counter = $this->makeUser();
        $this->grant($counter, ['B10.10S' => ['approve']]);
        $store = $this->store($counter);
        $this->stock($counter, $store, $this->drug($counter), 10);
        $take = $this->svc->createTake($store, null, $counter);
        $item = $take->items()->sole();

        $this->svc->recordCounts($take->fresh(), [$item->id => 9], [], $counter);
        $this->svc->submitTake($take->fresh(), $this->reason()->id, $counter);

        $approved = $this->svc->approveTake($take->fresh(), $counter->fresh());
        $this->assertSame('approved', $approved->status);
    }

    public function test_requires_approval_reason_stamps_approver(): void
    {
        $counter = $this->makeUser();
        $approver = $this->colleague($counter);
        $store = $this->store($counter);
        $store->assignedUsers()->syncWithoutDetaching([$approver->id]);
        $this->stock($counter, $store, $this->drug($counter), 10);
        $reason = StockAdjustmentReason::create([
            'code' => 'SECN', 'name' => 'Security variance', 'active' => true,
            'requires_approval' => true,
        ]);

        $take = $this->svc->createTake($store, null, $counter);
        $item = $take->items()->sole();
        $this->svc->recordCounts($take->fresh(), [$item->id => 8], [], $counter);
        $this->svc->submitTake($take->fresh(), $reason->id, $counter);
        $this->svc->approveTake($take->fresh(), $approver);

        // The supervisor IS the approver — Z-4 lived at the take level,
        // so their stamp lands on the movement (approver_is_poster).
        $leg = PharmacyStockMovement::where('type', 'adjustment')->sole();
        $this->assertSame($approver->id, $leg->approved_by);
    }

    public function test_found_stock_line_creates_batch_at_approval(): void
    {
        $counter = $this->makeUser();
        $approver = $this->colleague($counter);
        $store = $this->store($counter);
        $store->assignedUsers()->syncWithoutDetaching([$approver->id]);
        $drug = $this->drug($counter);
        $this->stock($counter, $store, $drug, 10, 'B1');
        $drugNew = $this->drug($counter); // zero ledger presence

        $take = $this->svc->createTake($store, null, $counter);
        $item = $take->items()->sole();
        $this->svc->recordCounts($take->fresh(), [$item->id => 10], [[
            'drug_id' => $drugNew->id, 'batch_no' => 'FOUND-1',
            'expires_at' => now()->addMonths(6)->toDateString(), 'counted' => 4,
        ]], $counter);
        $this->svc->submitTake($take->fresh(), $this->reason()->id, $counter);
        $this->svc->approveTake($take->fresh(), $approver);

        // The found batch now exists with the counted balance (I-2).
        $batch = PharmacyBatch::where('store_id', $store->id)
            ->where('drug_id', $drugNew->id)->where('batch_no', 'FOUND-1')->firstOrFail();
        $this->assertSame(4.0, $this->stock->balanceFor($store, $drugNew));
        $this->assertSame($batch->id, $take->items()->where('batch_no', 'FOUND-1')->first()->pharmacy_batch_id);
    }

    // ---------------- cancel ----------------

    public function test_cancel_needs_reason_and_active_status(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $this->stock($user, $store, $this->drug($user), 10);
        $take = $this->svc->createTake($store, null, $user);

        try {
            $this->svc->cancelTake($take, '', $user);
            $this->fail('expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason', $e->errors());
        }

        $cancelled = $this->svc->cancelTake($take->fresh(), 'Recount next week', $user);
        $this->assertSame('cancelled', $cancelled->status);
        $this->assertSame('Recount next week', $cancelled->cancel_reason);

        $this->expectException(ValidationException::class);
        $this->svc->cancelTake($cancelled->fresh(), 'Again', $user);
    }

    // ---------------- controlled register ----------------

    public function test_controlled_drug_variance_lands_in_register(): void
    {
        $counter = $this->makeUser();
        $approver = $this->colleague($counter);
        $store = $this->store($counter);
        $store->assignedUsers()->syncWithoutDetaching([$approver->id]);
        $drug = $this->drug($counter, ['controlled' => true]);
        $this->stock($counter, $store, $drug, 10);

        $take = $this->svc->createTake($store, null, $counter);
        $item = $take->items()->sole();
        $this->svc->recordCounts($take->fresh(), [$item->id => 8], [], $counter);
        $this->svc->submitTake($take->fresh(), $this->reason()->id, $counter);
        $this->svc->approveTake($take->fresh(), $approver);

        // I-10 — the −2 adjustment lands in the controlled register.
        $this->assertDatabaseHas('controlled_drug_register', [
            'store_id' => $store->id, 'drug_id' => $drug->id,
            'type' => 'adjustment', 'quantity' => -2,
        ]);
    }

    // ---------------- HTTP layer ----------------

    public function test_full_chain_over_the_wire(): void
    {
        $counter = $this->makeUser();
        $approver = $this->colleague($counter);
        $this->grant($counter, ['B10.10' => ['view', 'create', 'edit']]);
        $this->grant($approver, ['B10.10' => ['view', 'approve', 'void']]);
        $store = $this->store($counter);
        $store->assignedUsers()->syncWithoutDetaching([$approver->id]);
        $drug = $this->drug($counter);
        $this->stock($counter, $store, $drug, 10);
        $reason = $this->reason();

        // Open over HTTP → lands back on the list; the take is opened for counting.
        $this->actingAs($counter)->post('/stock-takes', ['store_id' => $store->id])
            ->assertRedirectContains('/stock-takes');
        $take = StockTake::sole();
        $item = $take->items()->sole();

        // Save the count → submit with reason → approve.
        $this->actingAs($counter)->post("/stock-takes/{$take->id}/count", [
            'counts' => [$item->id => 9],
        ])->assertSessionHas('success');
        $this->actingAs($counter)->post("/stock-takes/{$take->id}/submit", [
            'adjustment_reason_id' => $reason->id,
        ])->assertSessionHas('success');
        $this->assertSame('submitted', $take->fresh()->status);

        $this->actingAs($approver)->post("/stock-takes/{$take->id}/approve")
            ->assertSessionHas('success');
        $this->assertSame('approved', $take->fresh()->status);
        $this->assertSame(9.0, $this->stock->balanceFor($store, $drug));
    }

    public function test_http_gates_by_capability(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B10.10' => ['view', 'create', 'edit']]);
        $store = $this->store($user);
        $this->stock($user, $store, $this->drug($user), 10);
        $take = $this->svc->createTake($store, null, $user);
        $item = $take->items()->sole();
        TenantContext::set($user->company_id, $user->branch_id);

        // No cap → 403 + denied audit.
        $noperms = $this->colleague($user);
        $this->actingAs($noperms)->get('/stock-takes')->assertForbidden();
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B10.10']);

        // Unassigned user with the view cap → 404 (I-9 store scoping).
        $unassigned = $this->colleague($user);
        $this->grant($unassigned, ['B10.10' => ['view']]);
        $this->actingAs($unassigned)->get("/stock-takes/{$take->id}")->assertNotFound();

        // view-only can't count; edit can't approve; no void can't cancel.
        $viewer = $this->colleague($user);
        $this->grant($viewer, ['B10.10' => ['view']]);
        $store->assignedUsers()->syncWithoutDetaching([$viewer->id]);
        $this->actingAs($viewer)->post("/stock-takes/{$take->id}/count", [
            'counts' => [$item->id => 10],
        ])->assertForbidden();

        $this->actingAs($user)->post("/stock-takes/{$take->id}/approve")->assertForbidden();
    }

    public function test_show_page_props(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B10.10' => ['view', 'create', 'edit']]);
        $store = $this->store($user);
        $this->stock($user, $store, $this->drug($user), 10);
        $take = $this->svc->createTake($store, 'Cycle A', $user);

        $this->actingAs($user)->get("/stock-takes/{$take->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('StockTakes/Show')
                ->where('take.number', $take->take_number)
                ->where('take.status', 'open')
                ->has('lines', 1)
                ->where('lines.0.system', 10)
                ->has('reasons'));

        $this->actingAs($user)->get('/stock-takes')
            ->assertInertia(fn ($page) => $page
                ->component('StockTakes/Index')
                ->has('rows', 1)
                ->where('stats.active', 1));
    }
}
