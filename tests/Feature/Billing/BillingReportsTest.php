<?php

namespace Tests\Feature\Billing;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Patient;
use App\Models\PatientSponsor;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Sponsor;
use App\Models\User;
use App\Services\CashierShiftService;
use App\Services\ChargeService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B9.9 + B9.10 — the billing reports. Both DERIVE from the posted
 *  ledger (F-10): daily collection reconciles one cashier-day
 *  (receipts by method/cashier, refunds out, deposits held, net);
 *  debtors age open balances 0-30/31-60/61-90/90+ by raised date.
 *  CSV rides the export cap on its own route. */
class BillingReportsTest extends TestCase
{
    use RefreshDatabase;

    protected ChargeService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = app(ChargeService::class);
    }

    protected function makeUser(): User
    {
        $company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $branch = Branch::factory()->create(['company_id' => $company->id]);

        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $user->forceFill(['company_id' => $company->id, 'branch_id' => $branch->id])->save();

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

    protected function tenant(User $user): void
    {
        TenantContext::set($user->company_id, $user->branch_id);
    }

    protected function patient(User $user): Patient
    {
        $this->tenant($user);

        return Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
    }

    protected function invoice(User $user, float $total, ?Patient $patient = null, array $attrs = []): Invoice
    {
        $patient ??= $this->patient($user);

        return Invoice::create(array_merge([
            'patient_id' => $patient->id,
            'invoice_number' => 'INV-T'.str_pad((string) fake()->unique()->numberBetween(1, 99999), 5, '0', STR_PAD_LEFT),
            'status' => 'unpaid', 'payer' => 'patient',
            'total' => $total, 'paid_total' => 0,
            'source_type' => 'manual',
        ], $attrs));
    }

    // ---------------- B9.9 — daily collection ----------------

    /** The day's ledger reconciles: receipts counted per method, the
     *  refund nets out, the deposit sits held — stats and rows. */
    public function test_daily_collection_reconciles_the_day(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.9' => ['view']]);
        $this->tenant($user);
        app(CashierShiftService::class)->openShift($user, 100);

        $patient = $this->patient($user);
        $inv1 = $this->invoice($user, 200, $patient);
        $inv2 = $this->invoice($user, 100, $patient);
        $this->svc->recordPayment($inv1, 200, 'cash', $user);
        $this->svc->recordPayment($inv2, 100, 'mobile', $user, 'TXN-1');
        $this->svc->collectDeposit($patient, 500, 'cash', $user);

        // Refund leg: overpay then refund the credit.
        $inv3 = $this->invoice($user, 200, $patient);
        $this->svc->recordPayment($inv3, 200, 'cash', $user);
        $inv3->decrement('total', 50);
        $this->svc->issueRefund($inv3->fresh(), 50, 'cash', 'credit', $user);

        $response = $this->actingAs($user)->get('/billing/reports/daily-collection');
        $response->assertOk();
        $page = $response->viewData('page')['props'];
        $this->assertEquals(500.0, $page['stats']['collected']);   // 200+100+200
        $this->assertEquals(3, $page['stats']['receipts']);
        $this->assertEquals(50.0, $page['stats']['refunded']);
        $this->assertEquals(500.0, $page['stats']['deposits_taken']);
        $this->assertEquals(450.0, $page['stats']['net']);
        $this->assertCount(3, $page['rows']);
        $this->assertCount(2, $page['byMethod']);                  // cash + mobile
        $this->assertEquals(400.0, collect($page['byMethod'])->firstWhere('method', 'cash')['total']);
    }

    /** A different period shows nothing — the range picker scopes it. */
    public function test_daily_collection_scopes_to_the_date(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.9' => ['view']]);
        $this->tenant($user);
        app(CashierShiftService::class)->openShift($user, 100);
        $this->svc->recordPayment($this->invoice($user, 200), 200, 'cash', $user);

        $response = $this->actingAs($user)->get('/billing/reports/daily-collection?from=2001-01-01&to=2001-01-01');
        $page = $response->viewData('page')['props'];
        $this->assertEquals(0, $page['stats']['receipts']);
        $this->assertCount(0, $page['rows']);
    }

    public function test_daily_collection_export_rides_the_export_cap(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.9' => ['view']]); // no export cap
        $this->tenant($user);

        $this->actingAs($user)->get('/billing/reports/daily-collection-export')
            ->assertForbidden();

        $this->grant($user, ['B9.9' => ['view', 'export']]);
        $user->refresh(); // the new primary_role_id — drop the stale relation cache
        $response = $this->actingAs($user)->get('/billing/reports/daily-collection-export');
        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('content-type'));
        $this->assertStringContainsString('receipt', $response->streamedContent());
    }

    // ---------------- B9.10 — debtors ----------------

    /** Open balances age into buckets by the raised date; paid and
     *  cancelled bills never appear; patient vs sponsor split. */
    public function test_debtors_buckets_and_splits(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.10' => ['view']]);
        $this->tenant($user);

        $fresh = $this->invoice($user, 100);
        $old = $this->invoice($user, 200, null, ['created_at' => now()->subDays(45)]);
        $ancient = $this->invoice($user, 300, null, ['created_at' => now()->subDays(120)]);
        $part = $this->invoice($user, 200, null, ['paid_total' => 150, 'status' => 'part_paid']);
        $settled = $this->invoice($user, 500, null, ['paid_total' => 500, 'status' => 'paid']);

        // Sponsor-billed row lands in the sponsor split.
        $patient = $this->patient($user);
        $sponsor = Sponsor::create([
            'code' => 'NHIF', 'name' => 'National Insurer', 'sponsor_type' => 'insurer', 'active' => true,
        ]);
        $link = PatientSponsor::create([
            'patient_id' => $patient->id, 'sponsor_id' => $sponsor->id,
            'member_no' => 'MBR-1', 'is_primary' => true,
        ]);
        $sponsorInv = $this->invoice($user, 400, $patient, ['payer' => 'sponsor', 'patient_sponsor_id' => $link->id]);

        $response = $this->actingAs($user)->get('/billing/reports/debtors');
        $response->assertOk();
        $page = $response->viewData('page')['props'];

        $this->assertEquals(5, $page['stats']['invoices']); // settled row excluded
        $this->assertEquals(1050.0, $page['stats']['outstanding']); // 100+200+300+50+400
        $this->assertEquals(650.0, $page['stats']['patient']);
        $this->assertEquals(400.0, $page['stats']['sponsor']);

        $rows = collect($page['rows']);
        $this->assertEquals('0-30', $rows->firstWhere('id', $fresh->id)['bucket']);
        $this->assertEquals('31-60', $rows->firstWhere('id', $old->id)['bucket']);
        $this->assertEquals('90+', $rows->firstWhere('id', $ancient->id)['bucket']);
        $this->assertEquals(50.0, $rows->firstWhere('id', $part->id)['due']);
        $this->assertEquals('National Insurer', $rows->firstWhere('id', $sponsorInv->id)['sponsor']);
        $this->assertEquals(1050.0, collect($page['stats']['buckets'])->sum('due'));
    }

    public function test_debtors_export_rides_the_export_cap(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.10' => ['view']]);

        $this->actingAs($user)->get('/billing/reports/debtors-export')->assertForbidden();

        $this->grant($user, ['B9.10' => ['view', 'export']]);
        $user->refresh(); // drop the stale primaryRole relation cache
        $response = $this->actingAs($user)->get('/billing/reports/debtors-export');
        $response->assertOk();
        $this->assertStringContainsString('invoice', $response->streamedContent());
    }

    /** Reports read audit (page views are audited, S-shape). */
    public function test_report_views_are_audited(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.9' => ['view'], 'B9.10' => ['view']]);

        $this->actingAs($user)->get('/billing/reports/daily-collection')->assertOk();
        $this->actingAs($user)->get('/billing/reports/debtors')->assertOk();

        $this->assertDatabaseHas('audit_entries', ['action' => 'view', 'page_key' => 'B9.9']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'view', 'page_key' => 'B9.10']);
    }
}
