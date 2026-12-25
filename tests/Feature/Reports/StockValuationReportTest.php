<?php

namespace Tests\Feature\Reports;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Drug;
use App\Models\DrugPrice;
use App\Models\PharmacyBatch;
use App\Models\PharmacyStockMovement;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Services\StockValuationReportService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** B14.7 — stock valuation: the as-of snapshot over the signed ledger,
 *  batch unit_cost cost basis, generic approved DrugPrice sale value,
 *  I-9 store scoping, I-8 cost masking in props AND CSV, and the
 *  anomaly panel (negative on-hand, unpriced batches, dead stock). */
class StockValuationReportTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Branch $branch;
    protected Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $this->branch = Branch::factory()->create(['company_id' => $this->company->id]);
        TenantContext::set($this->company->id, $this->branch->id);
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

    protected function makeDrug(array $attrs = []): Drug
    {
        return Drug::factory()->create(array_merge([
            'company_id' => $this->company->id,
        ], $attrs));
    }

    protected function makeBatch(Store $store, Drug $drug, array $attrs = []): PharmacyBatch
    {
        return PharmacyBatch::create(array_merge([
            'store_id' => $store->id,
            'drug_id' => $drug->id,
            'batch_no' => 'B'.fake()->unique()->numerify('#####'),
            'expires_at' => now()->addDays(60)->toDateString(),
            'received_at' => now()->subMonth()->toDateString(),
            'unit_cost' => 10.0,
            'supplier_id' => Supplier::create([
                'company_id' => $this->company->id, 'code' => 'SUP'.fake()->unique()->numerify('###'),
                'name' => 'SuppCo-'.fake()->unique()->numerify('###'), 'active' => true,
            ])->id,
            'quarantined' => false, 'active' => true,
        ], $attrs));
    }

    /** A ledger line with an explicit timestamp — created_at is not
     *  fillable on the append-only model, so it's forced after create. */
    protected function move(PharmacyBatch $batch, string $type, float $qty, ?string $at = null): PharmacyStockMovement
    {
        $m = PharmacyStockMovement::create([
            'store_id' => $batch->store_id, 'drug_id' => $batch->drug_id,
            'pharmacy_batch_id' => $batch->id, 'type' => $type, 'quantity' => $qty,
        ]);
        if ($at) {
            $m->forceFill(['created_at' => $at])->save();
        }

        return $m;
    }

    protected function approvePrice(Drug $drug, float $price, string $effectiveFrom): void
    {
        DrugPrice::create([
            'drug_id' => $drug->id, 'patient_category_id' => null, 'price' => $price,
            'effective_from' => $effectiveFrom, 'status' => 'approved',
            'approved_by' => User::factory()->create([
                'company_id' => $this->company->id, 'branch_id' => $this->branch->id,
            ])->id,
            'approved_at' => now(),
        ]);
    }

    protected function assign(User $user, Store ...$stores): void
    {
        foreach ($stores as $s) {
            $user->assignedStores()->attach($s->id);
        }
    }

    public function test_requires_view_cap_and_renders(): void
    {
        $bare = $this->makeUser();
        $viewer = $this->makeUser(['B14.7' => ['view']]);
        $this->assign($viewer, $this->store);

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($bare)->get('/reports/stock-valuation')->assertForbidden();

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($viewer)->get('/reports/stock-valuation')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Reports/StockValuation'));
    }

    public function test_ledger_qty_cost_and_sale_value_math(): void
    {
        $user = $this->makeUser(['B14.7' => ['view', 'export'], 'B8.6' => ['edit']]);
        $this->assign($user, $this->store);
        $drug = $this->makeDrug(['name' => 'Amoxicillin', 'strength' => '250mg', 'reorder_level' => 20]);
        $batch = $this->makeBatch($this->store, $drug, ['unit_cost' => 10.0]);
        $this->move($batch, 'receipt', 100, now()->subDays(20)->toDateTimeString());
        $this->move($batch, 'dispense', -30, now()->subDays(5)->toDateTimeString());
        $this->approvePrice($drug, 15.0, now()->subDays(30)->toDateString());

        $r = app(StockValuationReportService::class)->report($user, null, true, null);

        $this->assertSame(70.0, $r['summary']['units']);
        $this->assertSame(700.0, $r['summary']['cost_value']);
        $this->assertSame(1050.0, $r['summary']['sale_value']);
        $this->assertSame(350.0, $r['summary']['margin']);
        $this->assertSame(50.0, $r['summary']['margin_pct']);
        $this->assertSame(1, $r['summary']['skus']);

        $line = $r['lines'][0];
        $this->assertSame(70.0, $line['qty']);
        $this->assertSame(10.0, $line['avg_unit_cost']);
        $this->assertSame(15.0, $line['sale_price']);
        $this->assertFalse($line['below_reorder']); // 70 > 20
        $this->assertFalse($line['dead_stock']); // movement 5d ago
    }

    public function test_as_of_reconstructs_history_and_rejects_future(): void
    {
        $user = $this->makeUser(['B14.7' => ['view']]);
        $this->assign($user, $this->store);
        $drug = $this->makeDrug();
        $batch = $this->makeBatch($this->store, $drug);
        $this->move($batch, 'receipt', 100, now()->subDays(20)->toDateTimeString());
        $this->move($batch, 'dispense', -30, now()->subDays(5)->toDateTimeString());

        $svc = app(StockValuationReportService::class);

        // As of 10 days ago the dispense hadn't happened — qty is 100.
        $past = $svc->report($user, now()->subDays(10)->toDateString(), true, null);
        $this->assertSame(100.0, $past['summary']['units']);

        // As of now it's 70.
        $now = $svc->report($user, null, true, null);
        $this->assertSame(70.0, $now['summary']['units']);

        $this->expectException(ValidationException::class);
        $svc->report($user, now()->addDay()->toDateString(), true, null);
    }

    public function test_weighted_cost_below_reorder_expiring_and_dead_stock(): void
    {
        $user = $this->makeUser(['B14.7' => ['view'], 'B8.6' => ['edit']]);
        $this->assign($user, $this->store);
        $drug = $this->makeDrug(['reorder_level' => 50]);

        // Two batches at different costs — weighted avg = (10×40 + 20×10)/50
        $cheap = $this->makeBatch($this->store, $drug, ['unit_cost' => 8.0, 'expires_at' => now()->addDays(200)->toDateString()]);
        $this->move($cheap, 'receipt', 40, now()->subDays(120)->toDateTimeString());
        $dear = $this->makeBatch($this->store, $drug, ['unit_cost' => 12.0, 'expires_at' => now()->addDays(30)->toDateString()]);
        $this->move($dear, 'receipt', 10, now()->subDays(120)->toDateTimeString());

        $r = app(StockValuationReportService::class)->report($user, null, true, null);
        $line = collect($r['lines'])->firstWhere('drug', $drug->label());

        // (40×8 + 10×12) = 440 over 50 units → avg 8.8
        $this->assertSame(440.0, $line['cost_value']);
        $this->assertSame(8.8, $line['avg_unit_cost']);
        $this->assertSame(50.0, $line['qty']);
        $this->assertTrue($line['below_reorder']); // 50 <= 50
        $this->assertSame(10.0, $line['expiring_90']); // only the 30-day batch
        $this->assertTrue($line['dead_stock']); // last move 120d ago
        $this->assertSame(1, $r['summary']['dead_stock']);
        $this->assertSame(1, $r['summary']['below_reorder']);
    }

    public function test_i9_store_scope_and_unassigned_store_refused(): void
    {
        $user = $this->makeUser(['B14.7' => ['view'], 'B8.6' => ['edit']]);
        $otherStore = Store::factory()->create(['company_id' => $this->company->id, 'active' => true]);
        $this->assign($user, $this->store); // NOT the other store
        $drug = $this->makeDrug();
        $b1 = $this->makeBatch($this->store, $drug);
        $this->move($b1, 'receipt', 10, now()->subDay()->toDateTimeString());
        $b2 = $this->makeBatch($otherStore, $drug);
        $this->move($b2, 'receipt', 99, now()->subDay()->toDateTimeString());

        $svc = app(StockValuationReportService::class);
        $r = $svc->report($user, null, true, null);
        $this->assertSame(10.0, $r['summary']['units']); // only my store
        $this->assertCount(1, $r['byStore']);

        // Asking for the unassigned store is refused (S-7).
        $this->expectException(ValidationException::class);
        $svc->report($user, null, true, $otherStore->id);
    }

    public function test_i8_masking_in_props_and_csv(): void
    {
        $user = $this->makeUser(['B14.7' => ['view', 'export']]); // NO B8.6.edit
        $this->assign($user, $this->store);
        $drug = $this->makeDrug();
        $batch = $this->makeBatch($this->store, $drug);
        $this->move($batch, 'receipt', 50, now()->subDay()->toDateTimeString());
        $this->approvePrice($drug, 15.0, now()->subDays(30)->toDateString());

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($user)->get('/reports/stock-valuation')->assertOk()
            ->assertInertia(fn ($p) => $p
                ->where('canCost', false)
                ->where('report.summary.cost_value', null)
                ->where('report.summary.sale_value', null)
                ->where('report.lines.0.qty', 50)
                ->where('report.lines.0.cost_value', null)
                ->where('report.lines.0.sale_price', null));

        // The CSV blanks the gated columns too.
        $csv = app(StockValuationReportService::class)
            ->exportRows(app(StockValuationReportService::class)->report($user, null, false, null), false);
        $header = collect($csv)->firstWhere(fn ($r) => ($r[0] ?? '') === 'LINES');
        $line = collect($csv)->filter(fn ($r) => ($r[0] ?? '') === '' && ($r[2] ?? null) === $drug->label())->first();
        $this->assertSame(50.0, $line[5]);
        $this->assertSame('', $line[6]);  // avg_unit_cost blanked
        $this->assertSame('', $line[8]);  // sale_price blanked
    }

    public function test_anomalies_negative_and_unpriced(): void
    {
        $user = $this->makeUser(['B14.7' => ['view'], 'B8.6' => ['edit']]);
        $this->assign($user, $this->store);
        $drug = $this->makeDrug();

        // Oversold batch — dispensed more than received.
        $neg = $this->makeBatch($this->store, $drug, ['unit_cost' => 5.0]);
        $this->move($neg, 'receipt', 10, now()->subDays(10)->toDateTimeString());
        $this->move($neg, 'dispense', -15, now()->subDays(5)->toDateTimeString());

        // Unpriced batch — no unit_cost.
        $unpriced = $this->makeBatch($this->store, $drug, ['unit_cost' => null]);
        $this->move($unpriced, 'receipt', 20, now()->subDays(3)->toDateTimeString());

        $r = app(StockValuationReportService::class)->report($user, null, true, null);
        $this->assertSame(1, $r['summary']['negative_lines']);
        $this->assertSame(1, $r['summary']['unpriced_batches']);
        $this->assertCount(1, $r['anomalies']); // one drug×store line holding both
        $a = $r['anomalies'][0];
        $this->assertSame(15.0, $a['qty']); // 10−15 + 20
        $this->assertTrue($a['negative']);
        $this->assertSame(1, $a['unpriced_batches']);
    }

    public function test_exports_gate_and_audit(): void
    {
        $bare = $this->makeUser(['B14.7' => ['view']]); // view but no export
        $this->assign($bare, $this->store);
        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($bare)->get('/reports/stock-valuation-export')->assertForbidden();

        $both = $this->makeUser(['B14.7' => ['view', 'export']]);
        $this->assign($both, $this->store);
        TenantContext::set($this->company->id, $this->branch->id);
        $response = $this->actingAs($both)->get('/reports/stock-valuation-export');
        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('content-type'));

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'export', 'module' => 'reporting', 'page_key' => 'B14.7',
            'user_id' => $both->id,
        ]);

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($both)->get('/reports/stock-valuation')->assertOk();
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'view', 'module' => 'reporting', 'page_key' => 'B14.7',
            'user_id' => $both->id,
        ]);
    }

    public function test_foreign_company_batches_invisible(): void
    {
        $user = $this->makeUser(['B14.7' => ['view', 'export'], 'B8.6' => ['edit']]);
        $this->assign($user, $this->store);
        $drug = $this->makeDrug();
        $b = $this->makeBatch($this->store, $drug);
        $this->move($b, 'receipt', 42, now()->subDay()->toDateTimeString());

        // A foreign company's store + batch + movement, bypassing tenant
        // scopes at write time so the rows exist but must never surface.
        $foreignCo = Company::firstOrCreate(['code' => 'OTHER'], ['name' => 'Other Co', 'is_active' => true]);
        $foreignStore = Store::factory()->create(['company_id' => $foreignCo->id, 'active' => true]);
        $foreignBatch = PharmacyBatch::withoutGlobalScopes()->create([
            'company_id' => $foreignCo->id, 'branch_id' => Branch::factory()->create(['company_id' => $foreignCo->id])->id,
            'store_id' => $foreignStore->id, 'drug_id' => $drug->id,
            'batch_no' => 'FB1', 'expires_at' => now()->addDays(30)->toDateString(),
            'received_at' => now()->subMonth()->toDateString(), 'unit_cost' => 9.0,
            'quarantined' => false, 'active' => true,
        ]);
        PharmacyStockMovement::withoutGlobalScopes()->create([
            'company_id' => $foreignCo->id, 'branch_id' => $foreignBatch->branch_id,
            'store_id' => $foreignStore->id, 'drug_id' => $drug->id,
            'pharmacy_batch_id' => $foreignBatch->id, 'type' => 'receipt', 'quantity' => 999,
            'created_by' => $user->id,
        ]);

        $r = app(StockValuationReportService::class)->report($user, null, true, null);
        $this->assertSame(42.0, $r['summary']['units']); // foreign 999 invisible
    }
}
