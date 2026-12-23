<?php

namespace Tests\Feature\Billing;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Patient;
use App\Models\PatientSponsor;
use App\Models\Payment;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Sponsor;
use App\Models\User;
use App\Services\ChargeService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** B9.3 — the collection battery: happy/part/overpay/zero/cancelled
 *  collects, V-8 client_ref replay, F-1 reversal with Z-4 SoD,
 *  reference-required methods, receipt print counting (F-9), and
 *  S-19 branch + permission scoping. */
class CollectionsTest extends TestCase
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

    /** F-6 — the cashier's open till; recordPayment/issueRefund bind
     *  every leg to it and reject outright when none is open. */
    protected function openShift(User $user): void
    {
        TenantContext::set($user->company_id, $user->branch_id);
        app(\App\Services\CashierShiftService::class)->openShift($user, 100);
    }

    /** An open invoice in the actor's branch, one line, total $total. */
    protected function openInvoice(User $user, float $total = 200, ?Patient $patient = null): Invoice
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $patient ??= Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);

        $invoice = Invoice::create([
            'patient_id' => $patient->id,
            'invoice_number' => 'INV-T'.str_pad((string) fake()->unique()->numberBetween(1, 99999), 5, '0', STR_PAD_LEFT),
            'status' => 'unpaid',
            'total' => $total,
            'paid_total' => 0,
            'source_type' => 'manual',
        ]);
        InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'description' => 'Amoxicillin 500mg cap ×10',
            'quantity' => 1,
            'unit_price' => $total,
            'total' => $total,
        ]);

        return $invoice;
    }

    // ---------------- collect ----------------

    /** Full settlement: payment posts, receipt number minted, invoice
     *  rolls to paid, and the cashier lands on the receipt page. */
    public function test_collect_posts_payment_and_settles_invoice(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.3' => ['view', 'create']]);
        $invoice = $this->openInvoice($user, 200);
        $this->openShift($user);

        $this->actingAs($user)
            ->post("/payments/invoices/{$invoice->id}", [
                'amount' => 200, 'method' => 'cash', 'client_ref' => 'ref-001',
            ])
            ->assertRedirectContains('/receipt')
            ->assertSessionHas('success');

        $invoice->refresh();
        $this->assertSame('paid', $invoice->status);
        $this->assertSame(200.0, (float) $invoice->paid_total);

        $payment = Payment::where('invoice_id', $invoice->id)->sole();
        $this->assertStringStartsWith('RCP', $payment->receipt_number);
        $this->assertSame('posted', $payment->status);
        $this->assertSame('ref-001', $payment->client_ref);
        $this->assertSame($user->id, $payment->received_by);

        // U-2 — the create is audited on page B9.3.
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B9.3', 'record_type' => Payment::class,
        ]);
    }

    /** Two partial payments roll unpaid → part_paid → paid. */
    public function test_partial_payments_roll_status(): void
    {
        $user = $this->makeUser();
        $invoice = $this->openInvoice($user, 200);
        $this->openShift($user);
        $svc = app(ChargeService::class);

        $svc->recordPayment($invoice, 50, 'cash', $user);
        $this->assertSame('part_paid', $invoice->fresh()->status);
        $this->assertSame(50.0, (float) $invoice->fresh()->paid_total);

        $svc->recordPayment($invoice, 150, 'mobile', $user, 'MP-88231');
        $invoice->refresh();
        $this->assertSame('paid', $invoice->status);
        $this->assertSame(200.0, (float) $invoice->paid_total);
        $this->assertSame('MP-88231', Payment::orderByDesc('id')->first()->reference);
    }

    /** F-5 — overpay, zero/negative, unknown method and cancelled
     *  invoices are all rejected; nothing posts. */
    public function test_invalid_collect_attempts_are_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.3' => ['view', 'create']]);
        $invoice = $this->openInvoice($user, 200);
        $this->openShift($user);

        // Overpay
        $this->actingAs($user)->post("/payments/invoices/{$invoice->id}", [
            'amount' => 250, 'method' => 'cash',
        ])->assertSessionHasErrors('amount');

        // Zero / negative
        $this->actingAs($user)->post("/payments/invoices/{$invoice->id}", [
            'amount' => 0, 'method' => 'cash',
        ])->assertSessionHasErrors('amount');

        // Unknown method
        $this->actingAs($user)->post("/payments/invoices/{$invoice->id}", [
            'amount' => 50, 'method' => 'cheque',
        ])->assertSessionHasErrors('method');

        // Cancelled invoice
        $cancelled = $this->openInvoice($user, 100);
        app(ChargeService::class)->cancelInvoice($cancelled, 'Test cancel', $user);
        $this->actingAs($user)->post("/payments/invoices/{$cancelled->id}", [
            'amount' => 50, 'method' => 'cash',
        ])->assertSessionHasErrors('invoice');

        $this->assertSame(0, Payment::count());
    }

    /** V-8 — a replayed collect (double-click / retry) returns the
     *  ORIGINAL payment; no second row, no double-crediting. */
    public function test_client_ref_replay_returns_original_payment(): void
    {
        $user = $this->makeUser();
        $invoice = $this->openInvoice($user, 200);
        $this->openShift($user);
        $svc = app(ChargeService::class);

        $first = $svc->recordPayment($invoice, 200, 'cash', $user, null, 'idem-xyz');
        $replay = $svc->recordPayment($invoice, 200, 'cash', $user, null, 'idem-xyz');

        $this->assertSame($first->id, $replay->id);
        $this->assertSame(1, Payment::count());
        $this->assertSame(200.0, (float) $invoice->fresh()->paid_total);
    }

    /** F-5 mobile/card/bank need an external transaction reference. */
    public function test_reference_required_for_non_cash_methods(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.3' => ['view', 'create']]);
        $invoice = $this->openInvoice($user, 200);
        $this->openShift($user);

        $this->actingAs($user)->post("/payments/invoices/{$invoice->id}", [
            'amount' => 200, 'method' => 'mobile',
        ])->assertSessionHasErrors('reference');

        $this->actingAs($user)->post("/payments/invoices/{$invoice->id}", [
            'amount' => 200, 'method' => 'mobile', 'reference' => 'MP-88231',
        ])->assertRedirectContains('/receipt');

        $this->assertSame('MP-88231', Payment::sole()->reference);
    }

    // ---------------- reversal (F-1 + Z-4) ----------------

    /** A second user can reverse: payment marked reversed with reason,
     *  invoice balance rolls back — rows never deleted (F-1/D-7). */
    public function test_reversal_rolls_balance_back_with_reason(): void
    {
        $cashier = $this->makeUser();
        $supervisor = $this->colleague($cashier);
        $this->grant($supervisor, ['B9.3' => ['view', 'void']]);
        $invoice = $this->openInvoice($cashier, 200);
        $this->openShift($cashier);
        $payment = app(ChargeService::class)->recordPayment($invoice, 200, 'cash', $cashier);
        $this->assertSame('paid', $invoice->fresh()->status);

        $this->actingAs($supervisor)
            ->post("/payments/{$payment->id}/reverse", ['reason' => 'Wrong amount tendered'])
            ->assertSessionHas('success');

        $payment->refresh();
        $this->assertSame('reversed', $payment->status);
        $this->assertSame('Wrong amount tendered', $payment->reversed_reason);

        $invoice->refresh();
        $this->assertSame('unpaid', $invoice->status);
        $this->assertSame(0.0, (float) $invoice->paid_total);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'reverse', 'page_key' => 'B9.3', 'record_id' => $payment->id,
        ]);
    }

    /** Z-4 — the collector can NEVER reverse their own receipt, even
     *  holding the void cap; the attempt is denied + audited. */
    public function test_collector_cannot_reverse_own_receipt(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.3' => ['view', 'create', 'void']]);
        $invoice = $this->openInvoice($user, 200);
        $this->openShift($user);
        $payment = app(ChargeService::class)->recordPayment($invoice, 200, 'cash', $user);

        $this->actingAs($user)
            ->post("/payments/{$payment->id}/reverse", ['reason' => 'Let me undo it'])
            ->assertSessionHasErrors('payment');

        $this->assertSame('posted', $payment->fresh()->status);
        $this->assertSame('paid', $invoice->fresh()->status);

        // The self-reversal attempt writes a denied audit (Z-4 trail).
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'page_key' => 'B9.3', 'record_id' => $payment->id,
        ]);
    }

    /** Reversal of a part-paid invoice lands back on part_paid. */
    public function test_reversal_on_part_paid_invoice(): void
    {
        $cashier = $this->makeUser();
        $supervisor = $this->colleague($cashier);
        $invoice = $this->openInvoice($cashier, 200);
        $this->openShift($cashier);
        $svc = app(ChargeService::class);
        $svc->recordPayment($invoice, 100, 'cash', $cashier);
        $p2 = $svc->recordPayment($invoice, 50, 'cash', $cashier);

        $svc->reversePayment($p2, 'Tender error', $supervisor);
        $invoice->refresh();
        $this->assertSame('part_paid', $invoice->status);
        $this->assertSame(100.0, (float) $invoice->paid_total);
    }

    // ---------------- receipt (F-9) ----------------

    /** Every receipt render counts; the second print arrives marked
     *  as a copy, and the print is audited (U-2). */
    public function test_receipt_counts_prints_and_marks_copy(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.3' => ['view', 'create']]);
        $invoice = $this->openInvoice($user, 200);
        $this->openShift($user);
        $payment = app(ChargeService::class)->recordPayment($invoice, 200, 'cash', $user);

        $this->actingAs($user)->get("/payments/{$payment->id}/receipt")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('copy', false));

        $this->actingAs($user)->get("/payments/{$payment->id}/receipt")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('copy', true));

        $this->assertSame(2, $payment->fresh()->printed_count);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'print', 'page_key' => 'B9.3', 'record_id' => $payment->id,
        ]);
    }

    // ---------------- worklist + scoping ----------------

    /** The worklist shows open invoices only by default, resolves the
     *  patient's identity, and never leaks another branch's bill. */
    public function test_worklist_shows_open_invoices_only(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.3' => ['view', 'create']]);
        $this->openShift($user);

        $open = $this->openInvoice($user, 200);
        $part = $this->openInvoice($user, 300);
        app(ChargeService::class)->recordPayment($part, 100, 'cash', $user);
        $settled = $this->openInvoice($user, 150);
        app(ChargeService::class)->recordPayment($settled, 150, 'cash', $user);

        $this->actingAs($user)->get('/payments')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('rows', 2)
                ->where('stats.open', 2)
                ->where('stats.today', 250)
            );
    }

    /** B9.12 — sponsor-papered bills never reach the till worklist:
     *  they queue on the Later Billing desk and settle via claims. */
    public function test_worklist_excludes_sponsor_billed_invoices(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.3' => ['view', 'create']]);

        $selfPay = $this->openInvoice($user, 200);
        $corporate = $this->openInvoice($user, 500);
        TenantContext::set($user->company_id, $user->branch_id);
        $sponsor = \App\Models\Sponsor::create([
            'code' => 'ACME', 'name' => 'Acme Corp', 'sponsor_type' => 'employer',
            'active' => true, 'display_order' => 0,
        ]);
        $link = \App\Models\PatientSponsor::create([
            'patient_id' => $corporate->patient_id, 'sponsor_id' => $sponsor->id,
            'member_no' => 'EMP-1', 'is_primary' => true,
        ]);
        $corporate->forceFill(['payer' => 'sponsor', 'patient_sponsor_id' => $link->id])->save();

        $this->actingAs($user)->get('/payments')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('rows', 1)
                ->where('rows.0.id', $selfPay->id)
                ->where('stats.open', 1)
                ->where('stats.outstanding', 200)
            );
    }

    /** A current PatientSponsor coverage link — in force right now. */
    protected function cover(Invoice $invoice, array $over = []): PatientSponsor
    {
        TenantContext::set($invoice->company_id, $invoice->branch_id);
        $sponsor = Sponsor::create([
            'code' => 'SP'.fake()->unique()->numberBetween(100, 999),
            'name' => 'Acme Corp', 'sponsor_type' => 'employer',
            'active' => true, 'display_order' => 0,
        ]);

        return PatientSponsor::create(array_merge([
            'patient_id' => $invoice->patient_id, 'sponsor_id' => $sponsor->id,
            'member_no' => 'EMP-1', 'is_primary' => true,
        ], $over));
    }

    /** B9.12 — a covered patient's patient-papered bill NEVER reaches
     *  the till: not in the worklist, not in the stats, and the collect
     *  verb itself refuses. The one way in is billing deliberately
     *  releasing it — assignPayer→patient sets `collect_at_till`. */
    public function test_covered_patients_bills_hide_until_billing_releases(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.3' => ['view', 'create'], 'B9.5' => ['edit']]);
        $this->openShift($user);

        $selfPay = $this->openInvoice($user, 200);
        $covered = $this->openInvoice($user, 500);
        $this->cover($covered);   // in-force coverage — payer still 'patient'

        // Hidden from the worklist AND the stats while covered.
        $this->actingAs($user)->get('/payments')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('rows', 1)
                ->where('rows.0.id', $selfPay->id)
                ->where('stats.open', 1)
                ->where('stats.outstanding', 200)
            );

        // The till refuses collection outright — it's the sponsor's paper.
        $this->actingAs($user)->post("/payments/invoices/{$covered->id}", [
            'amount' => 500, 'method' => 'cash',
        ])->assertSessionHasErrors('invoice');
        $this->assertSame(0, Payment::count());

        // Billing releases it — "Return to patient" = collect at till.
        $this->actingAs($user)->post("/billing/invoices/{$covered->id}/payer", [
            'payer' => 'patient',
        ])->assertRedirect();
        $this->assertTrue((bool) $covered->fresh()->collect_at_till);

        // Now it sits on the desk and collects normally.
        $this->actingAs($user)->get('/payments')
            ->assertInertia(fn ($page) => $page->has('rows', 2)->where('stats.open', 2));
        $this->actingAs($user)->post("/payments/invoices/{$covered->id}", [
            'amount' => 500, 'method' => 'cash',
        ])->assertRedirectContains('/receipt');
        $this->assertSame('paid', $covered->fresh()->status);
    }

    /** Re-papering a released bill to a sponsor takes it back off the
     *  till entirely — the flag clears with the assignment. */
    public function test_sponsor_papering_clears_the_till_release(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.3' => ['view'], 'B9.5' => ['edit']]);
        $invoice = $this->openInvoice($user, 500);
        $link = $this->cover($invoice);

        $this->actingAs($user)->post("/billing/invoices/{$invoice->id}/payer",
            ['payer' => 'patient'])->assertRedirect();
        $this->assertTrue((bool) $invoice->fresh()->collect_at_till);

        $this->actingAs($user)->post("/billing/invoices/{$invoice->id}/payer", [
            'payer' => 'sponsor', 'patient_sponsor_id' => $link->id,
        ])->assertRedirect();

        $invoice->refresh();
        $this->assertSame('sponsor', $invoice->payer);
        $this->assertFalse((bool) $invoice->collect_at_till);
    }

    /** Coverage only hides while in force — a lapsed link lets the
     *  patient's open bills back onto the desk. */
    public function test_lapsed_coverage_lets_the_bill_through(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.3' => ['view']]);
        $covered = $this->openInvoice($user, 500);
        $this->cover($covered, [
            'valid_from' => now()->subYear()->toDateString(),
            'valid_to' => now()->subDay()->toDateString(),   // lapsed
        ]);

        $this->actingAs($user)->get('/payments')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('rows', 1)->where('rows.0.id', $covered->id));
    }

    /** S-19 — a foreign-branch invoice 404s on every verb; no-cap users
     *  get 403 + a denied audit entry. */
    public function test_scope_and_permissions(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.3' => ['view', 'create']]);

        $foreign = $this->makeUser();
        $foreignInvoice = $this->openInvoice($foreign, 500);

        TenantContext::set($user->company_id, $user->branch_id);

        $this->actingAs($user)->get("/payments/invoices/{$foreignInvoice->id}")->assertNotFound();
        $this->actingAs($user)->post("/payments/invoices/{$foreignInvoice->id}", [
            'amount' => 10, 'method' => 'cash',
        ])->assertNotFound();

        $noperms = $this->colleague($user);
        $this->actingAs($noperms)->get('/payments')->assertForbidden();
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B9.3']);

        // A viewer without create can't post.
        $viewer = $this->colleague($user);
        $this->grant($viewer, ['B9.3' => ['view']]);
        $invoice = $this->openInvoice($user, 100);
        $this->actingAs($viewer)->post("/payments/invoices/{$invoice->id}", [
            'amount' => 10, 'method' => 'cash',
        ])->assertForbidden();
    }
}
