<?php

namespace Tests\Feature\Reports;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceDiscount;
use App\Models\InvoiceItem;
use App\Models\Patient;
use App\Models\PatientSponsor;
use App\Models\Payment;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Sponsor;
use App\Models\User;
use App\Services\RevenueReportService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B14.5 — revenue consolidation: accrual billing by service line and
 *  payer, window collections, discount leakage, and the window's own
 *  outstanding — with cancelled invoices, reversals, and foreign
 *  branches excluded. */
class RevenueReportTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Branch $branch;
    protected Patient $patient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $this->branch = Branch::factory()->create(['company_id' => $this->company->id]);
        TenantContext::set($this->company->id, $this->branch->id);
        $this->patient = Patient::factory()->create(['company_id' => $this->company->id, 'branch_id' => $this->branch->id]);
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

    protected function makeInvoice(array $attrs = []): Invoice
    {
        return Invoice::create(array_merge([
            'patient_id' => $this->patient->id,
            'invoice_number' => 'INV-'.fake()->unique()->numerify('######'),
            'status' => 'unpaid',
            'total' => 0, 'paid_total' => 0,
            'source_type' => 'manual', 'payer' => 'patient',
            'created_at' => now()->toDateTimeString(),
        ], $attrs));
    }

    protected function makeItem(Invoice $inv, array $attrs = []): InvoiceItem
    {
        return InvoiceItem::create(array_merge([
            'invoice_id' => $inv->id,
            'description' => 'Line',
            'quantity' => 1, 'unit_price' => 100, 'total' => 100,
            'source_type' => 'manual',
        ], $attrs));
    }

    protected function makePayment(Invoice $inv, array $attrs = []): Payment
    {
        return Payment::create(array_merge([
            'invoice_id' => $inv->id,
            'receipt_number' => 'RCT-'.fake()->unique()->numerify('######'),
            'amount' => 100, 'method' => 'cash',
            'status' => 'posted', 'received_at' => now()->toDateTimeString(),
        ], $attrs));
    }

    // --------------------------------------------------------------

    public function test_report_requires_view_cap_and_renders(): void
    {
        $bare = $this->makeUser();
        $viewer = $this->makeUser(['B14.5' => ['view']]);

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($bare)->get('/reports/revenue')->assertForbidden();

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($viewer)->get('/reports/revenue')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Reports/Revenue'));
    }

    public function test_service_lines_payers_and_net_math(): void
    {
        $sponsor = Sponsor::factory()->create(['company_id' => $this->company->id, 'name' => 'NHIF']);
        $link = PatientSponsor::create([
            'patient_id' => $this->patient->id, 'sponsor_id' => $sponsor->id, 'member_no' => 'M1',
        ]);

        // Patient-paid invoice: lab 500 + pharmacy 200 + a 50 discount line.
        $inv1 = $this->makeInvoice(['payer' => 'patient', 'total' => 650]);
        $this->makeItem($inv1, ['description' => 'FBC', 'total' => 500, 'source_type' => 'lab_order_item']);
        $this->makeItem($inv1, ['description' => 'Amoxicillin', 'total' => 200, 'source_type' => 'dispensation_item']);
        $this->makeItem($inv1, ['description' => 'Discount — hardship', 'quantity' => -1, 'total' => -50, 'source_type' => 'invoice_discount']);

        // Sponsor-billed invoice: imaging 800 − a 200 credit.
        $inv2 = $this->makeInvoice(['payer' => 'sponsor', 'patient_sponsor_id' => $link->id, 'total' => 600]);
        $this->makeItem($inv2, ['description' => 'X-ray', 'total' => 800, 'source_type' => 'imaging_order_item']);
        $this->makeItem($inv2, ['description' => 'X-ray credit', 'total' => -200, 'source_type' => 'imaging_order_item_credit']);

        // Cancelled invoice — invisible entirely.
        $inv3 = $this->makeInvoice(['status' => 'cancelled', 'total' => 999]);
        $this->makeItem($inv3, ['total' => 999, 'source_type' => 'lab_order_item']);

        $report = app(RevenueReportService::class)->report(now()->toDateString(), now()->toDateString());
        $s = $report['summary'];

        $this->assertSame(1300.0, $s['gross']);      // (500+200)+(800−200 credit) — discount line excluded
        $this->assertSame(50.0, $s['discounts']);
        $this->assertSame(1250.0, $s['net']);        // gross − discounts
        $this->assertSame(2, $s['invoices']);         // cancelled excluded

        $lines = collect($report['byLine'])->keyBy('line');
        $this->assertSame(500.0, $lines['Laboratory']['billed']);
        $this->assertSame(200.0, $lines['Pharmacy']['billed']);
        $this->assertSame(600.0, $lines['Radiology']['billed']); // net of the credit
        $this->assertSame(-50.0, $lines['Discounts & waivers']['billed']);

        $payers = collect($report['byPayer'])->keyBy('payer');
        $this->assertSame(700.0, $payers['Patient']['billed']);   // charge lines only
        $this->assertSame(600.0, $payers['Sponsor']['billed']);
        $this->assertSame('NHIF', $report['bySponsor'][0]['sponsor']);
        $this->assertSame(600.0, $report['bySponsor'][0]['billed']);
        $this->assertSame(46.2, $s['sponsor_pct']); // 600 sponsor / 1300 gross
    }

    public function test_collections_outstanding_and_day_breakdown(): void
    {
        $inv = $this->makeInvoice(['total' => 1000, 'paid_total' => 400]);
        $this->makeItem($inv, ['total' => 1000]);
        $this->makePayment($inv, ['amount' => 400, 'method' => 'cash']);
        $this->makePayment($inv, ['amount' => 150, 'method' => 'mobile']);
        $this->makePayment($inv, ['amount' => 999, 'status' => 'reversed']); // excluded
        // A payment received yesterday — outside the window.
        $this->makePayment($inv, ['amount' => 77, 'received_at' => now()->subDay()->toDateTimeString()]);

        $report = app(RevenueReportService::class)->report(now()->toDateString(), now()->toDateString());
        $s = $report['summary'];

        $this->assertSame(550.0, $s['collected']);
        $this->assertSame(600.0, $s['outstanding']); // 1000 − 400 on the window invoice
        $this->assertSame(1000.0, $report['byDay'][0]['net']);
        $this->assertSame(now()->toDateString(), $report['byDay'][0]['date']);

        $methods = collect($report['collections'])->keyBy('method');
        $this->assertSame(400.0, $methods['cash']['total']);
        $this->assertSame(150.0, $methods['mobile']['total']);
        $this->assertNull($methods->get('card'));
    }

    public function test_discount_register_and_foreign_branch(): void
    {
        $inv = $this->makeInvoice(['total' => 900]);
        $this->makeItem($inv, ['total' => 900]);

        InvoiceDiscount::create([
            'invoice_id' => $inv->id, 'kind' => 'waiver', 'mode' => 'amount',
            'value' => 100, 'amount' => 100, 'reason' => 'Social welfare',
            'status' => 'approved', 'decided_at' => now()->toDateTimeString(),
        ]);
        // Pending request — not yet money, excluded.
        InvoiceDiscount::create([
            'invoice_id' => $inv->id, 'kind' => 'discount', 'mode' => 'percent',
            'value' => 10, 'amount' => 0, 'reason' => 'Asked', 'status' => 'pending',
        ]);

        // Foreign-branch invoice — invisible.
        $otherBranch = Branch::factory()->create(['company_id' => $this->company->id]);
        TenantContext::flush();
        TenantContext::set($this->company->id, $otherBranch->id);
        $foreign = Invoice::create([
            'patient_id' => $this->patient->id,
            'invoice_number' => 'INV-FORGN', 'status' => 'unpaid',
            'total' => 5000, 'paid_total' => 0, 'source_type' => 'manual', 'payer' => 'patient',
        ]);
        InvoiceItem::create([
            'invoice_id' => $foreign->id, 'description' => 'Foreign',
            'quantity' => 1, 'unit_price' => 5000, 'total' => 5000, 'source_type' => 'manual',
        ]);
        TenantContext::flush();
        TenantContext::set($this->company->id, $this->branch->id);

        $report = app(RevenueReportService::class)->report(now()->toDateString(), now()->toDateString());

        $this->assertSame(900.0, $report['summary']['gross']); // foreign 5000 invisible
        $this->assertCount(1, $report['discounts']);
        $this->assertSame('waiver', $report['discounts'][0]['kind']);
        $this->assertSame('Social welfare', $report['discounts'][0]['reason']);
        $this->assertSame(100.0, $report['discounts'][0]['amount']);
        $this->assertSame($inv->invoice_number, $report['discounts'][0]['invoice']);
    }

    public function test_exports_gate_and_audit(): void
    {
        $viewer = $this->makeUser(['B14.5' => ['view']]);
        $both = $this->makeUser(['B14.5' => ['view', 'export']]);

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($viewer)->get('/reports/revenue-export')->assertForbidden();

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($both)->get('/reports/revenue')->assertOk();
        TenantContext::set($this->company->id, $this->branch->id);
        $r = $this->actingAs($both)->get('/reports/revenue-export')->assertOk();
        $this->assertStringContainsString('text/csv', $r->headers->get('content-type'));

        $this->assertDatabaseHas('audit_entries', ['action' => 'view', 'page_key' => 'B14.5']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'export', 'page_key' => 'B14.5']);
    }
}
