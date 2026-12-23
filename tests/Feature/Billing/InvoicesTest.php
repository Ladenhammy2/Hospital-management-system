<?php

namespace Tests\Feature\Billing;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InsuranceClaim;
use App\Models\Patient;
use App\Models\PatientSponsor;
use App\Models\Payment;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\ServiceItem;
use App\Models\ServiceItemPrice;
use App\Models\Sponsor;
use App\Models\User;
use App\Services\ChargeService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** B9.1 + B9.5 + B9.4 — the billing document: manual bills price via
 *  the patient's category tariff (F-2 — client prices discarded) or
 *  free-text lines with explicit prices; lines append while open;
 *  cancel refuses once money moved. B9.5 re-papers an untouched bill
 *  to a sponsor — the till then refuses payments and the invoice
 *  claims through B9.4 (CLM- draft → submitted). */
class InvoicesTest extends TestCase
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

    protected function item(User $user, float $price = 150, array $attrs = []): ServiceItem
    {
        $this->tenant($user);
        \Illuminate\Support\Facades\Auth::login($user);
        $item = ServiceItem::create(array_merge([
            'code' => 'S'.fake()->unique()->numberBetween(100, 9999),
            'name' => 'Dressing change', 'active' => true, 'display_order' => 0,
        ], $attrs));
        if ($price > 0) {
            ServiceItemPrice::create([
                'service_item_id' => $item->id, 'price' => $price,
                'effective_from' => today()->subDay(), 'status' => 'approved',
                'approved_by' => $user->id, 'approved_at' => now(),
            ]);
        }

        return $item;
    }

    protected function openInvoice(User $user, float $total = 200, ?Patient $patient = null): Invoice
    {
        $patient ??= $this->patient($user);

        $invoice = Invoice::create([
            'patient_id' => $patient->id,
            'invoice_number' => 'INV-T'.str_pad((string) fake()->unique()->numberBetween(1, 99999), 5, '0', STR_PAD_LEFT),
            'status' => 'unpaid', 'total' => $total, 'paid_total' => 0,
            'source_type' => 'manual',
        ]);
        InvoiceItem::create([
            'invoice_id' => $invoice->id, 'description' => 'Seed line',
            'quantity' => 1, 'unit_price' => $total, 'total' => $total,
        ]);

        return $invoice;
    }

    protected function sponsorLink(User $user, Patient $patient): PatientSponsor
    {
        $this->tenant($user);
        $sponsor = Sponsor::create([
            'code' => 'NHIF', 'name' => 'National Insurer', 'sponsor_type' => 'insurer',
            'active' => true, 'display_order' => 0,
        ]);

        return PatientSponsor::create([
            'patient_id' => $patient->id, 'sponsor_id' => $sponsor->id,
            'member_no' => 'MBR-1', 'is_primary' => true,
        ]);
    }

    // ---------------- B9.1 — manual bills ----------------

    /** Catalogue lines price server-side via the tariff (F-2); the
     *  client's unit_price is discarded entirely. */
    public function test_manual_invoice_prices_catalogue_lines_from_tariff(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $item = $this->item($user, 150);

        $invoice = $this->svc->createManualInvoice([
            'patient_id' => $patient->id, 'reason' => 'dressing clinic',
            'lines' => [
                ['service_item_id' => $item->id, 'unit_price' => 9999, 'quantity' => 2],
            ],
        ], $user);

        $this->assertEquals(300.0, (float) $invoice->total);
        $line = $invoice->items()->sole();
        $this->assertEquals(150.0, (float) $line->unit_price);
        $this->assertFalse((bool) $line->price_unresolved);
        $this->assertEquals('unpaid', $invoice->status);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'module' => 'billing', 'page_key' => 'B9.1',
        ]);
    }

    /** Free-text lines carry the explicit price; missing price or
     *  missing description refuse. */
    public function test_free_text_line_rules(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);

        $this->expectException(ValidationException::class);
        $this->svc->createManualInvoice([
            'patient_id' => $patient->id, 'reason' => 'misc',
            'lines' => [['description' => '', 'unit_price' => 10, 'quantity' => 1]],
        ], $user);
    }

    public function test_free_text_line_needs_price(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);

        $this->expectException(ValidationException::class);
        $this->svc->createManualInvoice([
            'patient_id' => $patient->id, 'reason' => 'misc',
            'lines' => [['description' => 'Wound dressing', 'quantity' => 1]],
        ], $user);
    }

    /** An unpriced catalogue item still posts — flagged
     *  price_unresolved so billing fixes the tariff, never blocks. */
    public function test_unpriced_catalogue_line_posts_flagged(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $item = $this->item($user, 0); // no tariff

        $invoice = $this->svc->createManualInvoice([
            'patient_id' => $patient->id, 'reason' => 'no tariff yet',
            'lines' => [['service_item_id' => $item->id, 'quantity' => 1]],
        ], $user);

        $line = $invoice->items()->sole();
        $this->assertTrue((bool) $line->price_unresolved);
        $this->assertEquals(0.0, (float) $line->unit_price);
    }

    /** Lines append to open bills; paid/cancelled take nothing. */
    public function test_add_line_appends_while_open(): void
    {
        $user = $this->makeUser();
        $invoice = $this->openInvoice($user, 200);
        $item = $this->item($user, 50);

        $this->svc->addInvoiceLine($invoice, [
            'service_item_id' => $item->id, 'quantity' => 1,
        ], 'added dressing', $user);

        $this->assertEquals(250.0, (float) $invoice->fresh()->total);
        $this->assertEquals(2, $invoice->items()->count());
    }

    public function test_add_line_refuses_paid_and_cancelled(): void
    {
        $user = $this->makeUser();
        $invoice = $this->openInvoice($user, 200);
        $invoice->forceFill(['status' => 'paid', 'paid_total' => 200])->save();

        try {
            $this->svc->addInvoiceLine($invoice, [
                'description' => 'x', 'unit_price' => 10, 'quantity' => 1,
            ], 'too late', $user);
            $this->fail('paid invoice took a line');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('invoice', $e->errors());
        }
    }

    /** A bill with money on it can't die — reverse receipts first (F-1). */
    public function test_cancel_refuses_when_money_moved(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.1' => ['view', 'void']]);
        $invoice = $this->openInvoice($user, 200);
        $invoice->forceFill(['paid_total' => 50, 'status' => 'part_paid'])->save();

        $this->actingAs($user)
            ->post("/billing/invoices/{$invoice->id}/cancel", ['reason' => 'cancel it'])
            ->assertSessionHasErrors('invoice');

        $this->assertNotEquals('cancelled', $invoice->fresh()->status);
    }

    public function test_cancel_voids_an_untouched_bill(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.1' => ['view', 'void']]);
        $invoice = $this->openInvoice($user, 200);

        $this->actingAs($user)
            ->post("/billing/invoices/{$invoice->id}/cancel", ['reason' => 'raised in error'])
            ->assertRedirect();

        $this->assertEquals('cancelled', $invoice->fresh()->status);
    }

    // ---------------- B9.5 — sponsor billing ----------------

    /** Sponsor assignment re-papers the bill — and the till then
     *  refuses its money outright. */
    public function test_sponsor_billed_invoice_refuses_till_payments(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $invoice = $this->openInvoice($user, 200, $patient);
        app(\App\Services\CashierShiftService::class)->openShift($user, 100);

        $this->svc->assignPayer($invoice, 'sponsor', $link, $user);
        $this->assertEquals('sponsor', $invoice->fresh()->payer);

        try {
            $this->svc->recordPayment($invoice->fresh(), 200, 'cash', $user);
            $this->fail('till took money on a sponsor bill');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('invoice', $e->errors());
        }
    }

    /** Coverage must belong to the patient and be in force. */
    public function test_assign_payer_validates_coverage(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $other = $this->patient($user);
        $foreignLink = $this->sponsorLink($user, $other);
        $invoice = $this->openInvoice($user, 200, $patient);

        try {
            $this->svc->assignPayer($invoice, 'sponsor', $foreignLink, $user);
            $this->fail('foreign coverage accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('patient_sponsor_id', $e->errors());
        }
    }

    /** Once money moved, the payer is locked — re-papering is a
     *  reversal+refund path, not a flag flip. */
    public function test_assign_payer_locks_after_payment(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $invoice = $this->openInvoice($user, 200, $patient);
        app(\App\Services\CashierShiftService::class)->openShift($user, 100);
        // B9.12 — a covered patient's bill only collects once billing
        // releases it to the till; then money moves and payer locks.
        $this->svc->assignPayer($invoice, 'patient', null, $user);
        $this->svc->recordPayment($invoice->fresh(), 50, 'cash', $user);

        try {
            $this->svc->assignPayer($invoice->fresh(), 'sponsor', $link, $user);
            $this->fail('payer reassigned after money moved');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payer', $e->errors());
        }
    }

    // ---------------- B9.4 — claim preparation ----------------

    /** Claims only exist on sponsor-billed invoices; preparing mints a
     *  CLM- draft, submitting stamps it — once. */
    public function test_claim_prepare_and_submit(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $link = $this->sponsorLink($user, $patient);
        $invoice = $this->openInvoice($user, 200, $patient);

        try {
            $this->svc->prepareClaim($invoice, null, $user);
            $this->fail('claim prepared on a patient bill');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('invoice', $e->errors());
        }

        $this->svc->assignPayer($invoice, 'sponsor', $link, $user);
        $claim = $this->svc->prepareClaim($invoice->fresh(), 'first claim', $user);

        $this->assertStringStartsWith('CLM-', $claim->claim_number);
        $this->assertEquals('draft', $claim->status);
        $this->assertEquals(200.0, (float) $claim->amount);

        $this->svc->submitClaim($claim, $user);
        $this->assertEquals('submitted', $claim->fresh()->status);
        $this->assertNotNull($claim->fresh()->submitted_at);

        try {
            $this->svc->submitClaim($claim->fresh(), $user);
            $this->fail('resubmitted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('claim', $e->errors());
        }
    }

    // ---------------- HTTP wire ----------------

    /** The full web path: search → create → show → payer → claim. */
    public function test_http_wire_manual_bill_to_claim(): void
    {
        $user = $this->makeUser();
        $this->grant($user, [
            'B9.1' => ['view', 'create', 'edit'],
            'B9.5' => ['view', 'edit'],
            'B9.4' => ['view', 'create', 'edit'],
        ]);
        $patient = $this->patient($user);
        $item = $this->item($user, 120);
        $link = $this->sponsorLink($user, $patient);

        $this->actingAs($user)->get('/billing/invoices')->assertOk();
        $this->actingAs($user)->get('/billing/invoices/patient-search?q='.$patient->mrn)
            ->assertOk()->assertJsonPath('rows.0.id', $patient->id);

        $response = $this->actingAs($user)->post('/billing/invoices', [
            'patient_id' => $patient->id, 'reason' => 'nurse clinic',
            'lines' => [['service_item_id' => $item->id, 'quantity' => 1]],
        ]);
        $response->assertRedirect();
        $invoice = Invoice::sole();
        $this->assertEquals(120.0, (float) $invoice->total);

        $this->actingAs($user)->get("/billing/invoices/{$invoice->id}")->assertOk();

        $this->actingAs($user)->post("/billing/invoices/{$invoice->id}/payer", [
            'payer' => 'sponsor', 'patient_sponsor_id' => $link->id,
        ])->assertRedirect();
        $this->assertEquals('sponsor', $invoice->fresh()->payer);

        $this->actingAs($user)->post("/billing/invoices/{$invoice->id}/claim", [])->assertRedirect();
        $claim = InsuranceClaim::sole();
        $this->assertEquals('draft', $claim->status);

        $this->actingAs($user)->post("/billing/claims/{$claim->id}/submit")->assertRedirect();
        $this->assertEquals('submitted', $claim->fresh()->status);
    }

    /** Per-verb caps gate the document verbs. */
    public function test_capabilities_gate_each_verb(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.1' => ['view']]);
        $patient = $this->patient($user);
        $invoice = $this->openInvoice($user, 200, $patient);

        $this->actingAs($user)->post('/billing/invoices', [
            'patient_id' => $patient->id, 'reason' => 'x',
            'lines' => [['description' => 'x', 'unit_price' => 10, 'quantity' => 1]],
        ])->assertForbidden();
        $this->actingAs($user)->post("/billing/invoices/{$invoice->id}/lines", [
            'description' => 'x', 'unit_price' => 10, 'quantity' => 1, 'reason' => 'x',
        ])->assertForbidden();
        $this->actingAs($user)->post("/billing/invoices/{$invoice->id}/cancel", [
            'reason' => 'x',
        ])->assertForbidden();
    }

    /** The claims register takes an optional from/to window on entry
     *  date — unset stays latest-first. */
    public function test_claims_register_honours_a_date_range(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.1' => ['view'], 'B9.4' => ['view'], 'B9.5' => ['view', 'edit']]);
        $patient = $this->patient($user);
        $invoice = $this->openInvoice($user, 200, $patient);
        $link = $this->sponsorLink($user, $patient);
        $this->svc->assignPayer($invoice, 'sponsor', $link, $user);
        $claim = $this->svc->prepareClaim($invoice->fresh(), 'old claim', $user);
        $claim->created_at = now()->subDays(6);
        $claim->save();

        $from = now()->subDays(7)->toDateString();
        $to = now()->subDays(5)->toDateString();

        $this->actingAs($user)->get('/billing/claims')
            ->assertInertia(fn ($p) => $p->has('rows', 1));
        $this->actingAs($user)->get('/billing/claims?from='.now()->toDateString())
            ->assertInertia(fn ($p) => $p->has('rows', 0));
        $this->actingAs($user)->get("/billing/claims?from={$from}&to={$to}")
            ->assertInertia(fn ($p) => $p->has('rows', 1)->where('filters.from', $from));
    }
}
