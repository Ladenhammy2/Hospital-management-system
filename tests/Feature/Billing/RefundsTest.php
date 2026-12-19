<?php

namespace Tests\Feature\Billing;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Patient;
use App\Models\Refund;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Services\ChargeService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** B9.7 — the refund battery: credit-balance payout (returns leave
 *  paid_total > total), cap enforcement, V-8 replay, F-1 reversal with
 *  Z-4 second user, cancelled-invoice edge, F-9 voucher counting and
 *  per-verb capability gating. */
class RefundsTest extends TestCase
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

    protected function openInvoice(User $user, float $total = 200): Invoice
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $patient = Patient::factory()->create([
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

    /** F-6 — the cashier's open till; recordPayment/issueRefund bind
     *  every leg to it and reject outright when none is open. */
    protected function openShift(User $user): void
    {
        TenantContext::set($user->company_id, $user->branch_id);
        app(\App\Services\CashierShiftService::class)->openShift($user, 100);
    }

    /** A settled invoice whose total was then credited down (the B8.5
     *  return path): paid_total > total → refundable credit. */
    protected function overpaidInvoice(User $user, float $total = 200, float $credit = 50): Invoice
    {
        $invoice = $this->openInvoice($user, $total);
        $this->openShift($user);
        $this->svc->recordPayment($invoice, $total, 'cash', $user);
        $invoice->decrement('total', $credit); // same mutation creditLine does

        return $invoice->fresh();
    }

    // ---------------- issue ----------------

    public function test_refund_posts_and_settles_the_credit(): void
    {
        $user = $this->makeUser();
        $invoice = $this->overpaidInvoice($user, 200, 50); // paid 200, total 150
        $this->assertSame(50.0, $this->svc->refundableBalance($invoice));

        $refund = $this->svc->issueRefund($invoice, 50, 'cash', 'Returned items', $user);

        $this->assertStringStartsWith('RFD', $refund->refund_number);
        $this->assertSame('posted', $refund->status);
        $this->assertSame($user->id, $refund->refunded_by);
        $this->assertSame('Returned items', $refund->reason);

        $invoice->refresh();
        $this->assertSame(150.0, (float) $invoice->paid_total);
        $this->assertSame('paid', $invoice->status); // paid_total == total again
        $this->assertSame(0.0, $this->svc->refundableBalance($invoice));

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B9.7', 'record_type' => Refund::class,
        ]);
    }

    public function test_partial_refund_leaves_remaining_credit(): void
    {
        $user = $this->makeUser();
        $invoice = $this->overpaidInvoice($user, 200, 50);

        $this->svc->issueRefund($invoice, 20, 'cash', 'Partial return payout', $user);

        $invoice->refresh();
        $this->assertSame(180.0, (float) $invoice->paid_total);
        $this->assertSame('paid', $invoice->status);
        $this->assertSame(30.0, $this->svc->refundableBalance($invoice));
    }

    public function test_no_credit_balance_rejects(): void
    {
        $user = $this->makeUser();
        $invoice = $this->openInvoice($user, 200);
        $this->openShift($user);
        $this->svc->recordPayment($invoice, 200, 'cash', $user); // settled, no credit

        try {
            $this->svc->issueRefund($invoice, 10, 'cash', 'No reason to refund', $user);
            $this->fail('expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('invoice', $e->errors());
        }
        $this->assertSame(0, Refund::count());
    }

    public function test_refund_caps_at_refundable(): void
    {
        $user = $this->makeUser();
        $invoice = $this->overpaidInvoice($user, 200, 50);

        try {
            $this->svc->issueRefund($invoice, 60, 'cash', 'Too much', $user);
            $this->fail('expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->errors());
        }
        $this->assertSame(0, Refund::count());
    }

    public function test_refund_input_guards(): void
    {
        $user = $this->makeUser();
        $invoice = $this->overpaidInvoice($user, 200, 50);

        foreach ([
            fn () => $this->svc->issueRefund($invoice, 0, 'cash', 'x', $user),
            fn () => $this->svc->issueRefund($invoice, -5, 'cash', 'x', $user),
            fn () => $this->svc->issueRefund($invoice, 10, 'cheque', 'x', $user),
            fn () => $this->svc->issueRefund($invoice, 10, 'mobile', 'reason', $user), // no reference
            fn () => $this->svc->issueRefund($invoice, 10, 'cash', '   ', $user),       // no reason
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('expected ValidationException');
            } catch (ValidationException) {
            }
        }
        $this->assertSame(0, Refund::count());
    }

    public function test_client_ref_replay_returns_original_refund(): void
    {
        $user = $this->makeUser();
        $invoice = $this->overpaidInvoice($user, 200, 50);

        $first = $this->svc->issueRefund($invoice, 50, 'cash', 'Return', $user, null, 'idem-ref-1');
        $replay = $this->svc->issueRefund($invoice, 50, 'cash', 'Return', $user, null, 'idem-ref-1');

        $this->assertSame($first->id, $replay->id);
        $this->assertSame(1, Refund::count());
        $this->assertSame(150.0, (float) $invoice->fresh()->paid_total);
    }

    public function test_non_cash_refund_carries_reference(): void
    {
        $user = $this->makeUser();
        $invoice = $this->overpaidInvoice($user, 200, 50);

        $refund = $this->svc->issueRefund($invoice, 50, 'mobile', 'Return', $user, 'MP-99117');

        $this->assertSame('MP-99117', $refund->reference);
    }

    // ---------------- reversal (F-1 + Z-4) ----------------

    public function test_reverse_refund_restores_the_credit(): void
    {
        $cashier = $this->makeUser();
        $supervisor = $this->colleague($cashier);
        $invoice = $this->overpaidInvoice($cashier, 200, 50);
        $refund = $this->svc->issueRefund($invoice, 50, 'cash', 'Return', $cashier);

        $this->svc->reverseRefund($refund, 'Refunded to wrong person', $supervisor);

        $refund->refresh();
        $this->assertSame('reversed', $refund->status);
        $this->assertSame($supervisor->id, $refund->reversed_by);
        $this->assertNotNull($refund->reversed_at);

        $invoice->refresh();
        $this->assertSame(200.0, (float) $invoice->paid_total); // credit restored
        $this->assertSame(50.0, $this->svc->refundableBalance($invoice));

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'reverse', 'page_key' => 'B9.7', 'record_id' => $refund->id,
        ]);
    }

    public function test_issuer_cannot_reverse_own_refund(): void
    {
        $user = $this->makeUser();
        $invoice = $this->overpaidInvoice($user, 200, 50);
        $refund = $this->svc->issueRefund($invoice, 50, 'cash', 'Return', $user);

        try {
            $this->svc->reverseRefund($refund, 'Undo mine', $user);
            $this->fail('expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('refund', $e->errors());
        }

        $this->assertSame('posted', $refund->fresh()->status);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'page_key' => 'B9.7', 'record_id' => $refund->id,
        ]);
    }

    public function test_double_reverse_rejected(): void
    {
        $cashier = $this->makeUser();
        $supervisor = $this->colleague($cashier);
        $invoice = $this->overpaidInvoice($cashier, 200, 50);
        $refund = $this->svc->issueRefund($invoice, 50, 'cash', 'Return', $cashier);

        $this->svc->reverseRefund($refund, 'First reversal', $supervisor);

        try {
            $this->svc->reverseRefund($refund, 'Again', $supervisor);
            $this->fail('expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('refund', $e->errors());
        }
    }

    public function test_cancelled_invoice_adjusts_money_but_keeps_status(): void
    {
        $user = $this->makeUser();
        $invoice = $this->overpaidInvoice($user, 200, 50);
        $invoice->forceFill(['status' => 'cancelled'])->save();

        $this->svc->issueRefund($invoice, 50, 'cash', 'Cancelled bill — money back', $user);

        $invoice->refresh();
        $this->assertSame('cancelled', $invoice->status);
        $this->assertSame(150.0, (float) $invoice->paid_total);
    }

    // ---------------- HTTP layer ----------------

    public function test_refund_over_the_wire_lands_on_voucher(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.3' => ['view'], 'B9.7' => ['view', 'create']]);
        $invoice = $this->overpaidInvoice($user, 200, 50);

        $this->actingAs($user)
            ->post("/payments/invoices/{$invoice->id}/refund", [
                'amount' => 50, 'method' => 'cash',
                'reason' => 'Returned items', 'client_ref' => 'http-ref-1',
            ])
            ->assertRedirectContains('/receipt')
            ->assertSessionHas('success');

        $refund = Refund::sole();
        $this->assertSame('http-ref-1', $refund->client_ref);
        $this->assertSame(150.0, (float) $invoice->fresh()->paid_total);
    }

    public function test_http_gates_by_capability(): void
    {
        $cashier = $this->makeUser();
        $this->grant($cashier, ['B9.7' => ['view', 'create', 'void']]);
        $invoice = $this->overpaidInvoice($cashier, 200, 50);

        // B9.3-only user can see the invoice but can't refund it.
        $collector = $this->colleague($cashier);
        $this->grant($collector, ['B9.3' => ['view', 'create', 'void']]);
        $this->actingAs($collector)
            ->post("/payments/invoices/{$invoice->id}/refund", [
                'amount' => 50, 'method' => 'cash', 'reason' => 'Try it',
            ])->assertForbidden();

        // B9.7.create can refund but not reverse; reversal needs void.
        $issuer = $this->colleague($cashier);
        $this->grant($issuer, ['B9.7' => ['create']]);
        $this->openShift($issuer);
        $this->actingAs($issuer)
            ->post("/payments/invoices/{$invoice->id}/refund", [
                'amount' => 50, 'method' => 'cash', 'reason' => 'Returned items',
            ])->assertRedirect();

        $refund = Refund::sole();
        $this->actingAs($issuer)
            ->post("/refunds/{$refund->id}/reverse", ['reason' => 'not allowed'])
            ->assertForbidden();

        // B9.7.view gates the voucher.
        $stranger = $this->colleague($cashier);
        $this->actingAs($stranger)->get("/refunds/{$refund->id}/receipt")->assertForbidden();
    }

    public function test_voucher_counts_prints_and_marks_copy(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.7' => ['view', 'create']]);
        $invoice = $this->overpaidInvoice($user, 200, 50);
        $refund = $this->svc->issueRefund($invoice, 50, 'cash', 'Return', $user);

        $this->actingAs($user)->get("/refunds/{$refund->id}/receipt")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Payments/RefundReceipt')->where('copy', false));

        $this->actingAs($user)->get("/refunds/{$refund->id}/receipt")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('copy', true));

        $this->assertSame(2, $refund->fresh()->printed_count);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'print', 'page_key' => 'B9.7', 'record_id' => $refund->id,
        ]);
    }

    public function test_invoice_page_exposes_refundable_and_history(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.3' => ['view'], 'B9.7' => ['view', 'create', 'void']]);
        $invoice = $this->overpaidInvoice($user, 200, 50);
        $this->svc->issueRefund($invoice, 20, 'cash', 'First leg', $user);

        $this->actingAs($user)->get("/payments/invoices/{$invoice->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('invoice.refundable', 30)
                ->has('refunds', 1)
            );
    }
}
