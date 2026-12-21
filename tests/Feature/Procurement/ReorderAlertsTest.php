<?php

namespace Tests\Feature\Procurement;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Drug;
use App\Models\PurchaseRequisition;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Services\PharmacyStockService;
use App\Services\ProcurementService;
use App\Services\ReorderAlertService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** B10.12 — reorder alerts: the derived worklist, the open-procurement
 *  guard (no double-ordering), the one-click PRQ draft, and I-9 scoping. */
class ReorderAlertsTest extends TestCase
{
    use RefreshDatabase;

    protected ReorderAlertService $svc;
    protected ProcurementService $proc;
    protected PharmacyStockService $stockSvc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = app(ReorderAlertService::class);
        $this->proc = app(ProcurementService::class);
        $this->stockSvc = app(PharmacyStockService::class);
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

    protected function grant(User $user, array $grants, ?float $limit = null): Role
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
                ['role_id' => $role->id, 'page_key' => $pageKey, 'limit_value' => $limit],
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

    protected function supplier(User $user): Supplier
    {
        $supplier = new Supplier;
        $supplier->forceFill([
            'company_id' => $user->company_id,
            'code' => 'SUP'.fake()->unique()->numberBetween(100, 999),
            'name' => 'Acme Meds '.fake()->unique()->numberBetween(100, 999),
            'active' => true,
        ]);
        $supplier->save();

        return $supplier;
    }

    protected function drug(User $user, array $attrs = []): Drug
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return Drug::factory()->create(array_merge([
            'company_id' => $user->company_id, 'active' => true,
        ], $attrs));
    }

    protected function receiveStock(Store $store, Drug $drug, float $qty, User $actor, string $batchNo = 'B1'): void
    {
        $this->stockSvc->receive($store, $drug, [
            'quantity' => $qty, 'batch_no' => $batchNo,
            'unit_cost' => 5.0, 'expires_at' => now()->addYear()->toDateString(),
        ], $actor);
    }

    // ---------------------------------------------------------------

    public function test_low_stock_drug_appears_on_alerts(): void
    {
        $buyer = $this->makeUser();
        $store = $this->store($buyer);
        $drug = $this->drug($buyer, ['reorder_level' => 10]);
        $this->receiveStock($store, $drug, 4, $buyer); // 4 ≤ 10 → low

        $alerts = $this->svc->alertsFor($buyer);

        $this->assertCount(1, $alerts);
        $row = $alerts->first();
        $this->assertSame($drug->id, $row['drug_id']);
        $this->assertSame('low', $row['severity']);
        $this->assertSame(4.0, $row['balance']);
        // suggested = level×2 − issuable = 20−4
        $this->assertSame(16.0, $row['suggested_qty']);
        $this->assertNull($row['in_flight']);
    }

    public function test_healthy_stock_is_absent(): void
    {
        $buyer = $this->makeUser();
        $store = $this->store($buyer);
        $drug = $this->drug($buyer, ['reorder_level' => 10]);
        $this->receiveStock($store, $drug, 40, $buyer);

        $this->assertCount(0, $this->svc->alertsFor($buyer));
    }

    public function test_zero_balance_is_critical(): void
    {
        $buyer = $this->makeUser();
        $this->store($buyer);
        $this->drug($buyer, ['reorder_level' => 10]); // never received

        $alerts = $this->svc->alertsFor($buyer);
        $this->assertSame('critical', $alerts->first()['severity']);
    }

    public function test_drug_without_reorder_level_is_ignored(): void
    {
        $buyer = $this->makeUser();
        $this->store($buyer);
        $this->drug($buyer, ['reorder_level' => null]);

        $this->assertCount(0, $this->svc->alertsFor($buyer));
    }

    public function test_open_requisition_marks_in_flight(): void
    {
        $buyer = $this->makeUser();
        $store = $this->store($buyer);
        $drug = $this->drug($buyer, ['reorder_level' => 10]);
        $this->receiveStock($store, $drug, 2, $buyer);

        $req = $this->proc->createRequisition($store, null,
            [['drug_id' => $drug->id, 'quantity' => 50]], null, null, $buyer);
        $this->proc->submitRequisition($req, $buyer);

        $row = $this->svc->alertsFor($buyer)->first();
        $this->assertSame($req->requisition_number, $row['in_flight']['ref']);
    }

    public function test_open_po_marks_in_flight_but_received_line_does_not(): void
    {
        $buyer = $this->makeUser();
        $approver = $this->colleague($buyer);
        $store = $this->store($buyer);
        $supplier = $this->supplier($buyer);
        $drugA = $this->drug($buyer, ['reorder_level' => 10]);
        $drugB = $this->drug($buyer, ['reorder_level' => 10]);
        $this->receiveStock($store, $drugA, 2, $buyer);
        $this->receiveStock($store, $drugB, 2, $buyer);

        // PO with drugA open (sent, nothing received) and drugB fully received.
        $po = $this->proc->createOrder($store, $supplier, [
            ['drug_id' => $drugA->id, 'quantity' => 50, 'unit_price' => 5],
            ['drug_id' => $drugB->id, 'quantity' => 5, 'unit_price' => 5],
        ], null, null, null, $buyer);
        $this->proc->submitOrder($po, $buyer);
        $this->proc->approveOrder($po, $approver);
        $this->proc->markSent($po, $buyer);
        $this->proc->postGrn($po->fresh(), [
            ['po_item_id' => $po->items->where('drug_id', $drugB->id)->first()->id,
                'qty_received' => 5, 'qty_rejected' => 0,
                'batch_no' => 'GB1', 'expires_at' => now()->addYear()->toDateString()],
        ], null, $buyer);

        $alerts = $this->svc->alertsFor($buyer)->keyBy('drug_id');
        $this->assertSame($po->po_number, $alerts[$drugA->id]['in_flight']['ref']);
        $this->assertStringContainsString('/procurement/orders/', $alerts[$drugA->id]['in_flight']['url']);
        $this->assertNull($alerts[$drugB->id]['in_flight']); // line fully received
    }

    public function test_draft_requisition_mints_prq_with_suggested_lines(): void
    {
        $buyer = $this->makeUser();
        $store = $this->store($buyer);
        $drug = $this->drug($buyer, ['reorder_level' => 10]);
        $this->receiveStock($store, $drug, 4, $buyer);

        [$req, $skipped] = $this->svc->draftRequisition($store, [$drug->id], $buyer);

        $this->assertSame('draft', $req->status);
        $this->assertSame($buyer->id, $req->requested_by);
        $this->assertEmpty($skipped);
        $line = $req->items->firstWhere('drug_id', $drug->id);
        $this->assertSame(16.0, (float) $line->quantity);
        $this->assertStringContainsString('Reorder alert', $line->note);
        // audited under B10.12
        $this->assertTrue(AuditEntry::where('action', 'create')
            ->where('page_key', 'B10.12')->exists());
    }

    public function test_draft_skips_healthy_and_covered_drugs(): void
    {
        $buyer = $this->makeUser();
        $store = $this->store($buyer);
        $healthy = $this->drug($buyer, ['reorder_level' => 10]);
        $covered = $this->drug($buyer, ['reorder_level' => 10]);
        $deficient = $this->drug($buyer, ['reorder_level' => 10]);
        $this->receiveStock($store, $healthy, 99, $buyer);
        $this->receiveStock($store, $covered, 1, $buyer);
        $this->receiveStock($store, $deficient, 1, $buyer);

        $req = $this->proc->createRequisition($store, null,
            [['drug_id' => $covered->id, 'quantity' => 20]], null, null, $buyer);

        [$prq, $skipped] = $this->svc->draftRequisition(
            $store, [$healthy->id, $covered->id, $deficient->id], $buyer);

        $this->assertCount(1, $prq->items);
        $this->assertSame($deficient->id, $prq->items->first()->drug_id);
        $this->assertCount(2, $skipped); // healthy + covered reported
    }

    public function test_draft_nothing_to_reorder_throws(): void
    {
        $buyer = $this->makeUser();
        $store = $this->store($buyer);
        $drug = $this->drug($buyer, ['reorder_level' => 10]);
        $this->receiveStock($store, $drug, 99, $buyer); // healthy

        try {
            $this->svc->draftRequisition($store, [$drug->id], $buyer);
            $this->fail('expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('drugs', $e->errors());
        }
    }

    public function test_draft_requires_store_assignment_and_audits(): void
    {
        $buyer = $this->makeUser();
        $outsider = $this->colleague($buyer);
        $store = $this->store($buyer); // outsider is NOT assigned
        $drug = $this->drug($buyer, ['reorder_level' => 10]);

        try {
            $this->svc->draftRequisition($store, [$drug->id], $outsider);
            $this->fail('expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('store', $e->errors());
        }
        $this->assertTrue(AuditEntry::where('action', 'denied')
            ->where('page_key', 'B10.12')->exists());
    }

    public function test_alerts_scoped_to_assigned_stores(): void
    {
        $buyer = $this->makeUser();
        $stranger = $this->colleague($buyer);
        $store = $this->store($buyer); // only buyer assigned
        $drug = $this->drug($buyer, ['reorder_level' => 10]);
        $this->receiveStock($store, $drug, 1, $buyer); // critically low

        $this->assertCount(1, $this->svc->alertsFor($buyer));
        $this->assertCount(0, $this->svc->alertsFor($stranger));
    }

    public function test_receipt_clears_the_alert(): void
    {
        $buyer = $this->makeUser();
        $store = $this->store($buyer);
        $drug = $this->drug($buyer, ['reorder_level' => 10]);
        $this->receiveStock($store, $drug, 3, $buyer);

        $this->assertCount(1, $this->svc->alertsFor($buyer));

        $this->receiveStock($store, $drug, 50, $buyer, 'B2'); // receipt lifts it

        $this->assertCount(0, $this->svc->alertsFor($buyer));
    }

    // ---------------- HTTP layer ----------------

    public function test_http_gates_by_capability(): void
    {
        $viewer = $this->makeUser();
        $this->grant($viewer, ['B10.12' => ['view']]);
        $store = $this->store($viewer);
        $drug = $this->drug($viewer, ['reorder_level' => 10]);
        $this->receiveStock($store, $drug, 1, $viewer);

        // viewer can see the worklist…
        $this->actingAs($viewer)->get('/alerts/reorder')
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Inventory/ReorderAlerts')
                ->has('alerts', 1)->has('stats.critical'));

        // …but can't draft (needs B10.1.create).
        $this->actingAs($viewer)->post('/alerts/reorder/requisition', [
            'store_id' => $store->id, 'drug_ids' => [$drug->id],
        ])->assertForbidden();

        // no B10.12.view → can't see it at all.
        $stranger = $this->colleague($viewer);
        $this->grant($stranger, ['B10.1' => ['view', 'create']]);
        $this->actingAs($stranger)->get('/alerts/reorder')->assertForbidden();
    }

    public function test_http_draft_requisition_end_to_end(): void
    {
        $buyer = $this->makeUser();
        $this->grant($buyer, ['B10.12' => ['view'], 'B10.1' => ['view', 'create']]);
        $store = $this->store($buyer);
        $drug = $this->drug($buyer, ['reorder_level' => 10]);
        $this->receiveStock($store, $drug, 4, $buyer);

        $this->actingAs($buyer)->post('/alerts/reorder/requisition', [
            'store_id' => $store->id, 'drug_ids' => [$drug->id],
        ])->assertRedirect('/procurement/requisitions');

        $req = PurchaseRequisition::sole();
        $this->assertSame('draft', $req->status);
        $this->assertStringContainsString('B10.12', $req->note);
        $this->assertSame(16.0, (float) $req->items->first()->quantity);
    }
}
