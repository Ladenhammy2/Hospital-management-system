<?php

namespace Tests\Feature\Reports;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Drug;
use App\Models\Encounter;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\LabReferral;
use App\Models\LabResult;
use App\Models\LabSample;
use App\Models\LabSection;
use App\Models\LabTest;
use App\Models\Patient;
use App\Models\PharmacyBatch;
use App\Models\PharmacyStockMovement;
use App\Models\RejectionReason;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Visit;
use App\Services\ExpiryReportService;
use App\Services\LabWorkloadReportService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B14.6 / B14.8 — lab workload/TAT + expiry valuation: the staged TAT
 *  chain off the first covering sample + first result, SLA % vs
 *  lab_tests.turnaround_hours, current-state backlog aging, and the
 *  forward-looking expiry ledger with I-8 cost masking in both page
 *  props and export rows. */
class LabAndExpiryReportsTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Branch $branch;
    protected User $collector;
    protected Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $this->branch = Branch::factory()->create(['company_id' => $this->company->id]);
        TenantContext::set($this->company->id, $this->branch->id);
        $this->collector = User::factory()->create([
            'company_id' => $this->company->id, 'branch_id' => $this->branch->id,
        ]);
        $this->store = Store::factory()->create(['company_id' => $this->company->id, 'active' => true]);
    }

    protected function makeUser(array $caps = []): User
    {
        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $user->forceFill(['company_id' => $this->company->id, 'branch_id' => $this->branch->id])->save();

        if ($caps) {
            $role = new Role;
            $role->forceFill([
                'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
                'data_scope' => 'facility', 'active' => true, 'company_id' => $this->company->id,
            ]);
            $role->save();
            foreach ($caps as $key => $list) {
                RolePermission::create(array_merge(
                    ['role_id' => $role->id, 'page_key' => $key],
                    collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                        ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $list)])->all()
                ));
            }
            $user->forceFill(['primary_role_id' => $role->id])->save();
        }

        return $user;
    }

    protected function makeVisit(): Visit
    {
        return Visit::factory()->create([
            'company_id' => $this->company->id, 'branch_id' => $this->branch->id,
            'patient_id' => Patient::factory()->create(['company_id' => $this->company->id, 'branch_id' => $this->branch->id])->id,
            'visit_number' => 'VIS-'.fake()->unique()->numerify('######'),
            'status' => 'completed', 'arrived_at' => now(), 'completed_at' => now(),
        ]);
    }

    protected function makeOrder(string $orderedAt, array $attrs = []): LabOrder
    {
        return LabOrder::factory()->create(array_merge([
            'encounter_id' => Encounter::factory()->create(['visit_id' => $this->makeVisit()->id])->id,
            'ordered_by' => $this->collector->id,
            'ordered_at' => $orderedAt,
        ], $attrs));
    }

    protected function makeItem(LabOrder $order, ?LabTest $test = null, array $attrs = []): LabOrderItem
    {
        return LabOrderItem::factory()->create(array_merge([
            'lab_order_id' => $order->id,
            'lab_test_id' => ($test ?? LabTest::factory()->create([
                'company_id' => $this->company->id,
                'lab_section_id' => LabSection::factory()->create(['company_id' => $this->company->id])->id,
            ]))->id,
        ], $attrs));
    }

    protected function collectFor(LabOrderItem $item, string $collected, ?string $received = null): LabSample
    {
        // The factory seeds its own company+branch — pass ours or the
        // sample lands outside the tenant scope and vanishes.
        $sample = LabSample::factory()->create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'lab_order_id' => $item->lab_order_id,
            'status' => 'received',
            'collected_by' => $this->collector->id,
            'collected_at' => $collected,
            'received_by' => $this->collector->id,
            'received_at' => $received,
        ]);
        $sample->items()->attach($item->id);

        return $sample;
    }

    protected function resultFor(LabOrderItem $item, string $entered, ?string $validated = null): LabResult
    {
        return LabResult::factory()->create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'lab_order_item_id' => $item->id,
            'version' => 1,
            'entered_by' => $this->collector->id,
            'entered_at' => $entered,
            'validated_by' => $validated ? $this->collector->id : null,
            'validated_at' => $validated,
            'status' => $validated ? 'final' : 'preliminary',
        ]);
    }

    // ---------------- B14.6 ----------------

    public function test_lab_report_requires_view_cap_and_renders(): void
    {
        $bare = $this->makeUser();
        $viewer = $this->makeUser(['B14.6' => ['view']]);

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($bare)->get('/reports/lab-workload')->assertForbidden();

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($viewer)->get('/reports/lab-workload')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Reports/LabWorkload'));
    }

    public function test_lab_tat_chain_and_sla(): void
    {
        $section = LabSection::factory()->create(['company_id' => $this->company->id, 'name' => 'Haematology']);
        $test = LabTest::factory()->create([
            'company_id' => $this->company->id, 'lab_section_id' => $section->id,
            'name' => 'FBC', 'turnaround_hours' => 4,
        ]);

        $today = now()->toDateString();

        // Full pipeline, 4h end-to-end — exactly on target.
        $o1 = $this->makeOrder($today.' 08:00:00', ['priority' => 'urgent']);
        $i1 = $this->makeItem($o1, $test, ['status' => 'verified']);
        $this->collectFor($i1, $today.' 08:30:00', $today.' 09:00:00');
        $this->resultFor($i1, $today.' 11:00:00', $today.' 12:00:00');

        // Pipeline that breached: order 08:00 → validated 20:00 = 12h > 4h target.
        $o2 = $this->makeOrder($today.' 08:00:00', ['priority' => 'stat']);
        $i2 = $this->makeItem($o2, $test, ['status' => 'verified']);
        $this->collectFor($i2, $today.' 08:15:00', $today.' 08:30:00');
        $this->resultFor($i2, $today.' 18:00:00', $today.' 20:00:00');

        // Cancelled item — invisible to TAT. (Same test can't repeat on
        // one order — unique lab_order_id×lab_test_id.)
        $i3 = $this->makeItem($o2, null, ['status' => 'cancelled']);

        $report = app(LabWorkloadReportService::class)->report($today, $today);
        $s = $report['summary'];

        $this->assertSame(3, $s['items']); // cancelled item still counts as ordered volume
        $this->assertSame(2, $s['completed']);
        $this->assertSame(8.0, $s['avg_e2e_h']); // (4 + 12) / 2
        $this->assertSame(50.0, $s['pct_on_target']); // 1 of 2 within 4h

        $stages = collect($report['stages'])->keyBy('stage');
        $this->assertSame(5.8, $stages['received→entered']['avg_h']); // (2h + 9.5h) / 2 = 5.75 → 5.8
        $this->assertSame(8.0, $stages['end-to-end']['avg_h']);
        $this->assertSame(12.0, $stages['end-to-end']['p90_h']); // sorted [240,720] → idx 1 → 720min

        $fbc = collect($report['byTest'])->firstWhere('test', 'FBC');
        $this->assertSame(2, $fbc['items']); // the cancelled line is a different test
        $this->assertSame(4, $fbc['target_h']);
        $this->assertSame(50.0, $fbc['pct_met']);

        $this->assertSame('Haematology', $report['bySection'][0]['section']);
        $priorities = collect($report['byPriority'])->keyBy('priority');
        $this->assertSame(12.0, $priorities['stat']['avg_tat_h']);
        $this->assertSame(4.0, $priorities['urgent']['avg_tat_h']);
    }

    public function test_lab_backlog_rejections_referrals_and_scope(): void
    {
        $today = now()->toDateString();

        // A still-open item ordered 3h ago → the 2–6h backlog bucket.
        $o = $this->makeOrder(now()->subHours(3)->toDateTimeString());
        $this->makeItem($o, null, ['status' => 'received']);

        // Rejected sample in-window.
        $reason = RejectionReason::create([
            'company_id' => $this->company->id, 'code' => 'HEM', 'name' => 'Haemolysed', 'active' => true,
        ]);
        // Relative times — a future-dated order would get a NEGATIVE backlog
        // age (Carbon 3 diffInMinutes is signed) and fall between buckets.
        $o2 = $this->makeOrder(now()->subMinutes(30)->toDateTimeString());
        $i2 = $this->makeItem($o2, null, ['status' => 'ordered']);
        $rej = LabSample::factory()->create([
            'company_id' => $this->company->id, 'branch_id' => $this->branch->id,
            'lab_order_id' => $o2->id, 'status' => 'rejected',
            'collected_by' => $this->collector->id, 'collected_at' => now()->subMinutes(20)->toDateTimeString(),
            'rejected_by' => $this->collector->id, 'rejected_at' => now()->subMinutes(10)->toDateTimeString(),
            'rejection_reason_id' => $reason->id,
        ]);
        $rej->items()->attach($i2->id);

        // One send-out awaiting return.
        LabReferral::factory()->create([
            'company_id' => $this->company->id, 'branch_id' => $this->branch->id,
            'lab_order_item_id' => $i2->id, 'status' => 'sent',
            'referred_to' => 'RefLab', 'sent_by' => $this->collector->id,
        ]);

        // Foreign-branch order — invisible.
        $otherBranch = Branch::factory()->create(['company_id' => $this->company->id]);
        TenantContext::flush();
        TenantContext::set($this->company->id, $otherBranch->id);
        $foreignOrder = LabOrder::factory()->create([
            'encounter_id' => Encounter::factory()->create(['visit_id' => $this->makeVisit()->id])->id,
            'ordered_at' => $today.' 09:00:00',
        ]);
        LabOrderItem::factory()->create(['lab_order_id' => $foreignOrder->id]);
        TenantContext::flush();
        TenantContext::set($this->company->id, $this->branch->id);

        // Yesterday→today window: the 3h-old order lands inside even
        // when the test runs just after midnight.
        $report = app(LabWorkloadReportService::class)
            ->report(now()->subDay()->toDateString(), $today);

        $this->assertSame(2, $report['summary']['items']); // foreign excluded
        $buckets = collect($report['backlog'])->keyBy('bucket');
        $this->assertSame(1, $buckets['2–6 h']['items']);   // the 3h-old open item
        $this->assertSame(1, $buckets['0–2 h']['items']);   // the 30-min-old open item
        $this->assertSame(
            $report['summary']['backlog_now'],
            collect($report['backlog'])->sum('items')        // buckets sum to the headline number
        );
        $this->assertSame(100.0, $report['summary']['rejection_rate']); // the only collected sample was rejected

        $rejRow = collect($report['rejections'])->firstWhere('reason', 'Haemolysed');
        $this->assertSame(1, $rejRow['count']);
        $this->assertSame(1, $report['referrals']['sent']);
        $this->assertSame(0, $report['referrals']['received']);
    }

    // ---------------- B14.8 ----------------

    protected function makeBatch(Store $store, array $attrs = []): PharmacyBatch
    {
        return PharmacyBatch::create(array_merge([
            'store_id' => $store->id,
            'drug_id' => Drug::factory()->create(['company_id' => $this->company->id])->id,
            'batch_no' => 'B'.fake()->unique()->numerify('#####'),
            'expires_at' => now()->addDays(15)->toDateString(),
            'received_at' => now()->subMonth()->toDateString(),
            'unit_cost' => 10.0,
            'supplier_id' => Supplier::create([
                'company_id' => $this->company->id, 'code' => 'SUP'.fake()->unique()->numerify('###'),
                'name' => 'SuppCo-'.fake()->unique()->numerify('###'), 'active' => true,
            ])->id,
            'quarantined' => false, 'active' => true,
        ], $attrs));
    }

    protected function stockIn(PharmacyBatch $batch, float $qty): void
    {
        PharmacyStockMovement::create([
            'store_id' => $batch->store_id, 'drug_id' => $batch->drug_id,
            'pharmacy_batch_id' => $batch->id, 'type' => 'receipt', 'quantity' => $qty,
        ]);
    }

    protected function assign(User $user, Store ...$stores): void
    {
        foreach ($stores as $s) {
            $user->assignedStores()->attach($s->id);
        }
    }

    public function test_expiry_requires_view_cap_and_renders(): void
    {
        $bare = $this->makeUser();
        $viewer = $this->makeUser(['B14.8' => ['view']]);
        $this->assign($viewer, $this->store);

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($bare)->get('/reports/expiry')->assertForbidden();

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($viewer)->get('/reports/expiry')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Reports/Expiry'));
    }

    public function test_expiry_buckets_ledger_qty_and_i8_masking(): void
    {
        $costHolder = $this->makeUser(['B14.8' => ['view'], 'B8.6' => ['edit']]);
        $noCost = $this->makeUser(['B14.8' => ['view']]);
        $this->assign($costHolder, $this->store);
        $this->assign($noCost, $this->store);

        // Expired batch (10d ago) 5 units @ 10 = 50; expiring in 15d 20 @ 10 = 200; 45d 7 @ 10 = 70; zero-qty batch excluded.
        $expired = $this->makeBatch($this->store, ['expires_at' => now()->subDays(10)->toDateString()]);
        $this->stockIn($expired, 5);
        $soon = $this->makeBatch($this->store, ['expires_at' => now()->addDays(15)->toDateString()]);
        $this->stockIn($soon, 20);
        $mid = $this->makeBatch($this->store, ['expires_at' => now()->addDays(45)->toDateString()]);
        $this->stockIn($mid, 7);
        $empty = $this->makeBatch($this->store, ['expires_at' => now()->addDays(5)->toDateString()]);
        $this->stockIn($empty, 0);
        // Beyond the 90d default horizon — invisible.
        $far = $this->makeBatch($this->store, ['expires_at' => now()->addDays(200)->toDateString()]);
        $this->stockIn($far, 100);

        $svc = app(ExpiryReportService::class);
        $from = now()->toDateString();
        $to = now()->addDays(90)->toDateString();

        $withCost = $svc->report($costHolder, $from, $to, true);
        $this->assertSame(1, $withCost['summary']['expired']);
        $this->assertSame(2, $withCost['summary']['expiring']);
        $this->assertSame(32.0, $withCost['summary']['units_at_risk']); // 5+20+7
        $this->assertSame(320.0, $withCost['summary']['value_at_risk']); // 50+200+70
        $this->assertNotNull($withCost['batches'][0]['unit_cost']);
        $this->assertNotNull($withCost['batches'][0]['supplier']);

        $matrix = collect($withCost['matrix'])->keyBy('bucket');
        $this->assertSame(5.0, $matrix['Expired']['units']);
        $this->assertSame(20.0, $matrix['≤30 days']['units']);
        $this->assertSame(7.0, $matrix['31–60 days']['units']);
        $this->assertArrayNotHasKey('>90 days', $matrix);

        // I-8: same report without cost — values masked to null.
        $without = $svc->report($noCost, $from, $to, false);
        $this->assertNull($without['summary']['value_at_risk']);
        $this->assertNull($without['batches'][0]['unit_cost']);
        $this->assertNull($without['batches'][0]['value']);
        $this->assertNull($without['batches'][0]['supplier']);
        $this->assertSame(32.0, $without['summary']['units_at_risk']); // qtys never gated

        // And the CSV masking — cost columns blank without B8.6.edit.
        $csv = $svc->exportRows($without, false);
        $batchHeader = collect($csv)->firstWhere(0, 'BATCHES');
        $valueIdx = array_search('value', $batchHeader);
        $firstDataRow = $csv[array_search($batchHeader, $csv) + 1];
        $this->assertSame('', $firstDataRow[$valueIdx]);
    }

    public function test_expiry_store_scope_i9_and_foreign_branch(): void
    {
        $user = $this->makeUser(['B14.8' => ['view']]);
        $otherStore = Store::factory()->create(['company_id' => $this->company->id, 'active' => true]);
        $this->assign($user, $this->store); // NOT the other store

        $b1 = $this->makeBatch($this->store, ['expires_at' => now()->addDays(10)->toDateString()]);
        $this->stockIn($b1, 5);
        $b2 = $this->makeBatch($otherStore, ['expires_at' => now()->addDays(10)->toDateString()]);
        $this->stockIn($b2, 99); // store outside assignment — invisible

        $svc = app(ExpiryReportService::class);
        $from = now()->toDateString();
        $to = now()->addDays(90)->toDateString();

        $report = $svc->report($user, $from, $to, false);
        $this->assertSame(5.0, $report['summary']['units_at_risk']);
        $this->assertCount(1, $report['batches']);

        // Asking for the unassigned store is refused (S-7).
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $svc->report($user, $from, $to, false, $otherStore->id);
    }

    public function test_exports_gate_and_audit(): void
    {
        $viewer = $this->makeUser(['B14.6' => ['view'], 'B14.8' => ['view']]);
        $both = $this->makeUser(['B14.6' => ['view', 'export'], 'B14.8' => ['view', 'export']]);
        $this->assign($both, $this->store);

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($viewer)->get('/reports/lab-workload-export')->assertForbidden();
        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($viewer)->get('/reports/expiry-export')->assertForbidden();

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($both)->get('/reports/lab-workload')->assertOk();
        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($both)->get('/reports/expiry')->assertOk();
        TenantContext::set($this->company->id, $this->branch->id);
        $r1 = $this->actingAs($both)->get('/reports/lab-workload-export')->assertOk();
        $this->assertStringContainsString('text/csv', $r1->headers->get('content-type'));
        TenantContext::set($this->company->id, $this->branch->id);
        $r2 = $this->actingAs($both)->get('/reports/expiry-export')->assertOk();
        $this->assertStringContainsString('text/csv', $r2->headers->get('content-type'));

        foreach (['B14.6', 'B14.8'] as $key) {
            $this->assertDatabaseHas('audit_entries', ['action' => 'view', 'page_key' => $key]);
            $this->assertDatabaseHas('audit_entries', ['action' => 'export', 'page_key' => $key]);
        }
    }
}
