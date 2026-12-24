<?php

namespace Tests\Feature\Procurement;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Drug;
use App\Models\PharmacyBatch;
use App\Models\PharmacyStockMovement;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Store;
use App\Models\User;
use App\Services\ConsumptionReportService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** B10.13 — consumption reports: a derived ledger rollup. Consumption
 *  (dispense/issue/usage) is separated from LOSSES (write-offs,
 *  supplier returns, negative adjustments) so shrinkage never inflates
 *  usage; transfer_out is memo only; value = leg qty × batch cost.
 *  Store filter is the actor's assigned stores (I-9) — foreign ids
 *  refused (S-7). */
class ConsumptionReportTest extends TestCase
{
    use RefreshDatabase;

    protected ConsumptionReportService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = app(ConsumptionReportService::class);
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

    /** A store the actor is assigned to (I-9). */
    protected function store(User $user, string $code = 'SRC'): Store
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $store = Store::factory()->create(['store_type' => 'pharmacy', 'active' => true]);
        $store->forceFill(['company_id' => $user->company_id, 'code' => $code])->save();
        $store->assignedUsers()->syncWithoutDetaching([$user->id]);

        return $store;
    }

    protected function batch(Store $store, Drug $drug, float $cost): PharmacyBatch
    {
        return PharmacyBatch::create([
            'store_id' => $store->id, 'drug_id' => $drug->id,
            'batch_no' => 'B'.fake()->unique()->numberBetween(1000, 9999),
            'unit_cost' => $cost, 'active' => true,
        ]);
    }

    /** A leg straight into the ledger (the report is read-only —
     *  seeding legs directly tests the reader, not the writers, which
     *  have their own suites). */
    protected function leg(Store $store, Drug $drug, string $type, float $qty, array $extra = []): PharmacyStockMovement
    {
        $m = PharmacyStockMovement::create(array_merge([
            'store_id' => $store->id, 'drug_id' => $drug->id,
            'type' => $type, 'quantity' => $qty,
        ], $extra));
        // created_at isn't fillable — back-date via a direct update.
        if (isset($extra['created_at'])) {
            PharmacyStockMovement::whereKey($m->id)
                ->update(['created_at' => $extra['created_at'], 'updated_at' => $extra['created_at']]);
        }

        return $m->fresh();
    }

    // ---------------- the core split ----------------

    /** dispense + issue + usage sum into consumption, per-drug. */
    public function test_consumption_aggregates_by_drug_and_type(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $drug = Drug::factory()->create(['company_id' => $user->company_id]);
        $batch = $this->batch($store, $drug, 10.0);

        $this->leg($store, $drug, 'dispense', -3, ['pharmacy_batch_id' => $batch->id]);
        $this->leg($store, $drug, 'issue', -2, ['pharmacy_batch_id' => $batch->id]);
        $this->leg($store, $drug, 'usage', -1, ['pharmacy_batch_id' => $batch->id]);

        $r = $this->svc->report($user, null, today()->toDateString(), today()->toDateString());

        $this->assertSame(6.0, $r['summary']['consumed_qty']);
        $this->assertSame(60.0, $r['summary']['consumed_value']);
        $this->assertCount(1, $r['byDrug']);
        $row = $r['byDrug'][0];
        $this->assertSame(3.0, $row['dispense_qty']);
        $this->assertSame(2.0, $row['issue_qty']);
        $this->assertSame(1.0, $row['usage_qty']);
        $this->assertSame(6.0, $row['consumed_qty']);
        $this->assertSame(60.0, $row['consumed_value']);
    }

    /** Write-offs and supplier returns land in losses — never in
     *  consumption. */
    public function test_losses_never_inflate_consumption(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $drug = Drug::factory()->create(['company_id' => $user->company_id]);
        $batch = $this->batch($store, $drug, 10.0);

        $this->leg($store, $drug, 'dispense', -5, ['pharmacy_batch_id' => $batch->id]);
        $this->leg($store, $drug, 'expiry_writeoff', -2, ['pharmacy_batch_id' => $batch->id]);
        $this->leg($store, $drug, 'supplier_return', -1, ['pharmacy_batch_id' => $batch->id]);
        $this->leg($store, $drug, 'return_writeoff', -1, ['pharmacy_batch_id' => $batch->id]);

        $r = $this->svc->report($user, null, today()->toDateString(), today()->toDateString());

        $this->assertSame(5.0, $r['summary']['consumed_qty']);
        $this->assertSame(4.0, $r['summary']['loss_qty']);
        $this->assertSame(40.0, $r['summary']['loss_value']);

        $types = collect($r['losses'])->pluck('qty', 'type');
        $this->assertSame(2.0, $types['expiry_writeoff']);
        $this->assertSame(1.0, $types['supplier_return']);
        $this->assertSame(1.0, $types['return_writeoff']);
    }

    /** transfer_out is memo — the goods are still ours; counting them
     *  would double-count the destination's consumption. */
    public function test_transfers_are_memo_not_consumption(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $drug = Drug::factory()->create(['company_id' => $user->company_id]);
        $batch = $this->batch($store, $drug, 10.0);

        $this->leg($store, $drug, 'transfer_out', -7, ['pharmacy_batch_id' => $batch->id]);
        $this->leg($store, $drug, 'dispense', -3, ['pharmacy_batch_id' => $batch->id]);

        $r = $this->svc->report($user, null, today()->toDateString(), today()->toDateString());

        $this->assertSame(3.0, $r['summary']['consumed_qty']);
        $this->assertSame(0.0, $r['summary']['loss_qty']);
        $this->assertSame(7.0, $r['transfers']['qty']);
        $this->assertSame(70.0, $r['transfers']['value']);
    }

    /** Only NEGATIVE adjustment legs count as losses — a stock-take
     *  surplus is inbound, out of this report's scope. */
    public function test_adjustment_legs_negative_only(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $drug = Drug::factory()->create(['company_id' => $user->company_id]);
        $batch = $this->batch($store, $drug, 10.0);

        $this->leg($store, $drug, 'adjustment', -2, ['pharmacy_batch_id' => $batch->id]);
        $this->leg($store, $drug, 'adjustment', 5, ['pharmacy_batch_id' => $batch->id]);

        $r = $this->svc->report($user, null, today()->toDateString(), today()->toDateString());

        $this->assertSame(0.0, $r['summary']['consumed_qty']);
        $this->assertSame(2.0, $r['summary']['loss_qty']);
        $this->assertSame(1, collect($r['losses'])->where('type', 'adjustment')->count());
    }

    /** Value weights by the BATCH's cost — the D-8 receipt snapshot,
     *  not a current price. */
    public function test_value_weights_by_batch_cost(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'cost_price' => 3.0]);
        $cheap = $this->batch($store, $drug, 10.0);
        $dear = $this->batch($store, $drug, 20.0);

        $this->leg($store, $drug, 'dispense', -2, ['pharmacy_batch_id' => $cheap->id]); // 20
        $this->leg($store, $drug, 'dispense', -1, ['pharmacy_batch_id' => $dear->id]);  // 20
        $this->leg($store, $drug, 'dispense', -4);                                       // no batch → drug cost 3 → 12

        $r = $this->svc->report($user, null, today()->toDateString(), today()->toDateString());

        $this->assertSame(52.0, $r['summary']['consumed_value']); // 20+20+12
    }

    // ---------------- scoping ----------------

    /** Store filter + date window bound the scan; an unassigned store
     *  refuses outright (I-9/S-7). */
    public function test_store_filter_window_and_membership(): void
    {
        $user = $this->makeUser();
        $mine = $this->store($user, 'MINE');
        $other = $this->store($this->colleague($user), 'THEIRS');
        $drug = Drug::factory()->create(['company_id' => $user->company_id]);
        $batch = $this->batch($mine, $drug, 10.0);
        $otherBatch = $this->batch($other, $drug, 10.0);

        $this->leg($mine, $drug, 'dispense', -3, ['pharmacy_batch_id' => $batch->id]);
        $this->leg($other, $drug, 'dispense', -9, ['pharmacy_batch_id' => $otherBatch->id]);
        $this->leg($mine, $drug, 'dispense', -2, [
            'pharmacy_batch_id' => $batch->id,
            'created_at' => now()->subDays(10), 'updated_at' => now()->subDays(10),
        ]);

        // All my stores, today only → the -3, not the -2 (window) nor -9 (other store).
        $r = $this->svc->report($user, null, today()->toDateString(), today()->toDateString());
        $this->assertSame(3.0, $r['summary']['consumed_qty']);

        // The other store isn't mine → refused.
        try {
            $this->svc->report($user, $other->id, today()->toDateString(), today()->toDateString());
            $this->fail('unassigned store must refuse');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('store', $e->errors());
        }

        // Wide window catches the older leg.
        $r = $this->svc->report($user, null, now()->subDays(15)->toDateString(), today()->toDateString());
        $this->assertSame(5.0, $r['summary']['consumed_qty']);
    }

    /** Reversed and absurd windows refuse cleanly. */
    public function test_range_guards(): void
    {
        $user = $this->makeUser();
        try {
            $this->svc->range('2026-12-31', '2026-12-01');
            $this->fail('reversed range must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('from', $e->errors());
        }
        try {
            $this->svc->range('2025-01-01', '2026-12-31');
            $this->fail('over-span must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('to', $e->errors());
        }
    }

    /** Detail drill returns the legs with batch + provenance. */
    public function test_detail_drill(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $drug = Drug::factory()->create(['company_id' => $user->company_id]);
        $batch = $this->batch($store, $drug, 10.0);

        $leg = $this->leg($store, $drug, 'dispense', -3, ['pharmacy_batch_id' => $batch->id]);
        $this->leg($store, $drug, 'expiry_writeoff', -1, ['pharmacy_batch_id' => $batch->id]);

        $rows = $this->svc->detail($user, $store->id, $drug->id,
            today()->toDateString(), today()->toDateString());

        $this->assertCount(2, $rows);
        $d = $rows->firstWhere('id', $leg->id);
        $this->assertSame($batch->batch_no, $d['batch']);
        $this->assertSame('dispense', $d['type']);
        $this->assertSame(30.0, $d['value']);
    }

    // ---------------- HTTP ----------------

    /** Page + export gate on B10.13 view/export caps. */
    public function test_http_caps(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $drug = Drug::factory()->create(['company_id' => $user->company_id]);
        $this->leg($store, $drug, 'dispense', -3, ['pharmacy_batch_id' => $this->batch($store, $drug, 10)->id]);

        $this->grant($user, ['B10.13' => ['view']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $this->actingAs($user)->get('/reports/consumption')->assertOk();
        // view-only: no export cap → 403
        $this->actingAs($user)->get('/reports/consumption-export')->assertForbidden();

        $this->grant($user, ['B10.13' => ['view', 'export']]);
        $resp = $this->actingAs($user->fresh())->get('/reports/consumption-export');
        $resp->assertOk();
        $this->assertStringContainsString('text/csv', $resp->headers->get('content-type'));

        $noperms = $this->colleague($user);
        $this->actingAs($noperms)->get('/reports/consumption')->assertForbidden();
    }

    /** A store in another branch is not "unassigned" — it's UNKNOWN. */
    public function test_foreign_store_is_refused(): void
    {
        $user = $this->makeUser();
        $this->store($user);
        $foreigner = $this->makeUser(); // different branch
        $foreign = $this->store($foreigner, 'FRGN');

        try {
            $this->svc->report($user, $foreign->id, today()->toDateString(), today()->toDateString());
            $this->fail('foreign store must refuse');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('store', $e->errors());
        }
    }
}
