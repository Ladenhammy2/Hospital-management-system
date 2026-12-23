<?php

namespace Tests\Feature\Billing;

use App\Models\Branch;
use App\Models\CashierShift;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Services\CashierShiftService;
use App\Services\ChargeService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** B9.8 — the cashier-shift battery (F-6): open/close/approve lifecycle
 *  with expected-cash derivation and variance reasons, Z-4 supervisor
 *  sign-off (+ B9.8S override), strict shift binding on payments and
 *  refunds, closed-shift read-only on reversals, and per-verb gating. */
class ShiftsTest extends TestCase
{
    use RefreshDatabase;

    protected CashierShiftService $svc;
    protected ChargeService $charges;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = app(CashierShiftService::class);
        $this->charges = app(ChargeService::class);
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

    /** F-6 — open the user's till with tenant context set (the
     *  BelongsTo* traits fill company/branch from it on create). */
    protected function till(User $user, float $float = 100, ?string $counter = null): CashierShift
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return $this->svc->openShift($user, $float, $counter);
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
            'description' => 'Consultation',
            'quantity' => 1,
            'unit_price' => $total,
            'total' => $total,
        ]);

        return $invoice;
    }

    // ---------------- open ----------------

    public function test_open_mints_sequence_and_one_per_cashier(): void
    {
        $user = $this->makeUser();
        TenantContext::set($user->company_id, $user->branch_id);

        $shift = $this->till($user, 150, 'Counter 1');

        $this->assertStringStartsWith('SHF', $shift->shift_number);
        $this->assertSame('open', $shift->status);
        $this->assertSame(150.0, (float) $shift->opening_float);
        $this->assertNotNull($shift->opened_at);
        $this->assertSame($shift->id, $this->svc->openShiftFor($user)?->id);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B9.8', 'record_id' => $shift->id,
        ]);

        // A second open while one is live is rejected — the user row
        // lock serializes concurrent opens (V-9).
        $this->expectException(ValidationException::class);
        $this->till($user, 50);
    }

    public function test_open_rejects_negative_float(): void
    {
        $user = $this->makeUser();
        $this->expectException(ValidationException::class);
        $this->till($user, -10);
    }

    // ---------------- strict F-6 binding ----------------

    public function test_payment_without_open_shift_rejected(): void
    {
        $user = $this->makeUser();
        $invoice = $this->openInvoice($user, 200);

        try {
            $this->charges->recordPayment($invoice, 200, 'cash', $user);
            $this->fail('expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('shift', $e->errors());
        }
        $this->assertSame(0, Payment::count());
        $this->assertSame('unpaid', $invoice->fresh()->status);
    }

    public function test_refund_without_open_shift_rejected(): void
    {
        $user = $this->makeUser();
        $this->till($user, 0);
        $invoice = $this->openInvoice($user, 200);
        $this->charges->recordPayment($invoice, 200, 'cash', $user);
        $invoice->decrement('total', 50); // leave credit

        // Close the only shift — now refunding has no open till.
        $this->svc->closeShift($this->svc->openShiftFor($user), 200, null, $user);

        try {
            $this->charges->issueRefund($invoice->fresh(), 50, 'cash', 'Return', $user);
            $this->fail('expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('shift', $e->errors());
        }
        $this->assertSame(0, Refund::count());
    }

    public function test_payment_binds_to_the_open_shift(): void
    {
        $user = $this->makeUser();
        $shift = $this->till($user, 0);
        $invoice = $this->openInvoice($user, 200);

        $payment = $this->charges->recordPayment($invoice, 200, 'cash', $user);

        $this->assertSame($shift->id, $payment->cashier_shift_id);
        $this->assertSame(200.0, $shift->fresh()->expectedCash());
    }

    // ---------------- close: expected cash + variance ----------------

    public function test_expected_cash_derives_from_posted_cash_legs(): void
    {
        $user = $this->makeUser();
        $shift = $this->till($user, 100);
        $invoice = $this->openInvoice($user, 300);
        $invoice2 = $this->openInvoice($user, 300);

        $this->charges->recordPayment($invoice, 200, 'cash', $user);
        $this->charges->recordPayment($invoice2, 200, 'mobile', $user, 'MP-1'); // not drawer cash
        $invoice->decrement('total', 150); // B8.5-style return: total 150 < paid 200 → 50 credit
        $this->charges->issueRefund($invoice->fresh(), 30, 'cash', 'Return', $user);

        // 100 float + 200 cash in − 30 cash refund = 270 (mobile excluded).
        $this->assertSame(270.0, $shift->fresh()->expectedCash());
    }

    public function test_close_balanced_shift(): void
    {
        $user = $this->makeUser();
        $shift = $this->till($user, 100);
        $invoice = $this->openInvoice($user, 200);
        $this->charges->recordPayment($invoice, 200, 'cash', $user);

        $closed = $this->svc->closeShift($shift, 300, null, $user); // 100 + 200

        $this->assertSame('closed', $closed->status);
        $this->assertSame(300.0, (float) $closed->expected_cash);
        $this->assertSame(0.0, (float) $closed->variance);
        $this->assertNull($closed->variance_reason);
        $this->assertNotNull($closed->closed_at);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B9.8', 'record_id' => $shift->id,
        ]);
    }

    public function test_close_with_variance_requires_reason(): void
    {
        $user = $this->makeUser();
        $shift = $this->till($user, 100);
        $invoice = $this->openInvoice($user, 200);
        $this->charges->recordPayment($invoice, 200, 'cash', $user);

        // No reason → rejected.
        try {
            $this->svc->closeShift($shift, 250, null, $user);
            $this->fail('expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('variance_reason', $e->errors());
        }
        $this->assertSame('open', $shift->fresh()->status);

        // With a reason → closes, variance recorded.
        $closed = $this->svc->closeShift($shift->fresh(), 250, 'Missing receipt in drawer', $user);
        $this->assertSame('closed', $closed->status);
        $this->assertSame(-50.0, (float) $closed->variance);
        $this->assertSame('Missing receipt in drawer', $closed->variance_reason);
    }

    public function test_close_rejects_negative_and_non_owner(): void
    {
        $user = $this->makeUser();
        $other = $this->colleague($user);
        $shift = $this->till($user, 100);

        $this->expectException(ValidationException::class);
        $this->svc->closeShift($shift, -5, null, $user);

        // Another cashier can't close someone else's till — denied + audited.
        try {
            $this->svc->closeShift($shift, 100, null, $other);
            $this->fail('expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('shift', $e->errors());
        }
        $this->assertSame('open', $shift->fresh()->status);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'page_key' => 'B9.8', 'record_id' => $shift->id,
        ]);
    }

    public function test_double_close_rejected(): void
    {
        $user = $this->makeUser();
        $shift = $this->till($user, 100);
        $this->svc->closeShift($shift, 100, null, $user);

        $this->expectException(ValidationException::class);
        $this->svc->closeShift($shift->fresh(), 100, null, $user);
    }

    // ---------------- approve: Z-4 + B9.8S ----------------

    public function test_supervisor_approves_closed_shift(): void
    {
        $cashier = $this->makeUser();
        $supervisor = $this->colleague($cashier);
        $shift = $this->till($cashier, 100);
        $this->svc->closeShift($shift, 120, 'Over by change float', $cashier);

        $approved = $this->svc->approveShift($shift->fresh(), 'Counted together', $supervisor);

        $this->assertSame('approved', $approved->status);
        $this->assertSame($supervisor->id, $approved->approved_by);
        $this->assertSame('Counted together', $approved->approval_note);
    }

    public function test_cashier_cannot_approve_own_shift(): void
    {
        $cashier = $this->makeUser();
        $shift = $this->till($cashier, 100);
        $this->svc->closeShift($shift, 100, null, $cashier);

        try {
            $this->svc->approveShift($shift->fresh(), null, $cashier);
            $this->fail('expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('approval', $e->errors());
        }
        $this->assertSame('closed', $shift->fresh()->status);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'page_key' => 'B9.8', 'record_id' => $shift->id,
        ]);
    }

    public function test_self_approval_with_override_capability(): void
    {
        $cashier = $this->makeUser();
        $this->grant($cashier, ['B9.8S' => ['approve']]);
        $shift = $this->till($cashier, 100);
        $this->svc->closeShift($shift, 100, null, $cashier);

        $approved = $this->svc->approveShift($shift->fresh(), null, $cashier->fresh());
        $this->assertSame('approved', $approved->status);
    }

    public function test_approve_rejects_open_or_approved_shift(): void
    {
        $cashier = $this->makeUser();
        $supervisor = $this->colleague($cashier);
        $shift = $this->till($cashier, 100);

        try {
            $this->svc->approveShift($shift, null, $supervisor);
            $this->fail('expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('shift', $e->errors());
        }

        $this->svc->closeShift($shift, 100, null, $cashier);
        $this->svc->approveShift($shift->fresh(), null, $supervisor);

        $this->expectException(ValidationException::class);
        $this->svc->approveShift($shift->fresh(), null, $supervisor);
    }

    // ---------------- closed shift read-only (F-6) ----------------

    public function test_reversal_blocked_once_shift_closed(): void
    {
        $cashier = $this->makeUser();
        $supervisor = $this->colleague($cashier);
        $shift = $this->till($cashier, 0);
        $invoice = $this->openInvoice($cashier, 200);
        $payment = $this->charges->recordPayment($invoice, 200, 'cash', $cashier);
        $invoice->decrement('total', 50); // credit balance for the refund
        $this->charges->issueRefund($invoice->fresh(), 50, 'cash', 'Return', $cashier);
        $refund = Refund::sole();

        $this->svc->closeShift($shift->fresh(), 150, null, $cashier); // 200 in − 50 out

        // Receipt reversal — the till is closed, read-only.
        try {
            $this->charges->reversePayment($payment, 'Too late', $supervisor);
            $this->fail('expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payment', $e->errors());
        }

        // Refund reversal — same story.
        try {
            $this->charges->reverseRefund($refund->fresh(), 'Too late', $supervisor);
            $this->fail('expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('refund', $e->errors());
        }

        $this->assertSame('posted', $payment->fresh()->status);
        $this->assertSame('posted', $refund->fresh()->status);
    }

    // ---------------- HTTP layer ----------------

    public function test_open_close_approve_over_the_wire(): void
    {
        $cashier = $this->makeUser();
        // One role covering billing + till — a second grant() would swap
        // primary_role_id while the cached primaryRole relation on this
        // instance still points at the old role.
        $this->grant($cashier, ['B9.3' => ['view', 'create'], 'B9.8' => ['view', 'create', 'edit']]);
        $supervisor = $this->colleague($cashier);
        $this->grant($supervisor, ['B9.8' => ['view', 'approve']]);
        $invoice = $this->openInvoice($cashier, 200);

        // Open over HTTP → lands on the show page.
        $this->actingAs($cashier)->post('/shifts', [
            'opening_float' => 100, 'counter' => 'Main',
        ])->assertRedirectContains('/shifts');
        $shift = CashierShift::sole();
        $this->assertStringStartsWith('SHF', $shift->shift_number);

        // Collect a cash payment — binds to the shift.
        $this->actingAs($cashier)->post("/payments/invoices/{$invoice->id}", [
            'amount' => 200, 'method' => 'cash',
        ])->assertRedirectContains('/receipt');
        $this->assertSame($shift->id, Payment::sole()->cashier_shift_id);

        // Close with the counted drawer (100 + 200 = 300).
        $this->actingAs($cashier)->post("/shifts/{$shift->id}/close", [
            'declared_cash' => 300,
        ])->assertSessionHas('success');
        $this->assertSame('closed', $shift->fresh()->status);

        // Supervisor approves.
        $this->actingAs($supervisor)->post("/shifts/{$shift->id}/approve", [])
            ->assertSessionHas('success');
        $this->assertSame('approved', $shift->fresh()->status);
    }

    public function test_http_gates_by_capability(): void
    {
        $cashier = $this->makeUser();
        $shift = $this->till($cashier, 0);
        TenantContext::set($cashier->company_id, $cashier->branch_id);

        // No cap → 403 + denied audit.
        $noperms = $this->colleague($cashier);
        $this->actingAs($noperms)->get('/shifts')->assertForbidden();
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B9.8']);

        // view-only can't open.
        $viewer = $this->colleague($cashier);
        $this->grant($viewer, ['B9.8' => ['view']]);
        $this->actingAs($viewer)->post('/shifts', ['opening_float' => 0])->assertForbidden();

        // create-only can't close.
        $opener = $this->colleague($cashier);
        $this->grant($opener, ['B9.8' => ['view', 'create']]);
        $this->actingAs($opener)->post("/shifts/{$shift->id}/close", [
            'declared_cash' => 0,
        ])->assertForbidden();

        // edit-only can't approve.
        $editor = $this->colleague($cashier);
        $this->grant($editor, ['B9.8' => ['view', 'edit']]);
        $this->actingAs($editor)->post("/shifts/{$shift->id}/approve", [])->assertForbidden();
    }

    public function test_index_and_show_scoping(): void
    {
        $cashier = $this->makeUser();
        $this->grant($cashier, ['B9.8' => ['view', 'create', 'edit']]);
        $other = $this->colleague($cashier);
        $this->grant($other, ['B9.8' => ['view', 'create']]);
        $supervisor = $this->colleague($cashier);
        $this->grant($supervisor, ['B9.8' => ['view', 'approve']]);

        TenantContext::set($cashier->company_id, $cashier->branch_id);
        $myShift = $this->till($cashier, 0);
        $theirShift = $this->till($other, 0);

        // Cashier sees only their own shifts; another cashier's show 404s.
        $this->actingAs($cashier)->get('/shifts')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('rows', 1)
                ->where('rows.0.id', $myShift->id)
                ->where('supervisor', false)
                ->where('ownOpenShift.id', $myShift->id));

        $this->actingAs($cashier)->get("/shifts/{$theirShift->id}")->assertNotFound();

        // Supervisor sees all + can open anyone's show page.
        $this->actingAs($supervisor)->get('/shifts')
            ->assertInertia(fn ($page) => $page->has('rows', 2)->where('supervisor', true));
        $this->actingAs($supervisor)->get("/shifts/{$myShift->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('shift.id', $myShift->id)
                ->where('shift.own', false));
    }

    /** The register takes an optional from/to window on opened_at. */
    public function test_index_honours_a_date_range(): void
    {
        $cashier = $this->makeUser();
        $this->grant($cashier, ['B9.8' => ['view', 'create']]);
        TenantContext::set($cashier->company_id, $cashier->branch_id);
        $shift = $this->till($cashier, 0);
        $shift->opened_at = now()->subDays(6);
        $shift->save();

        $from = now()->subDays(7)->toDateString();
        $to = now()->subDays(5)->toDateString();

        $this->actingAs($cashier)->get('/shifts')
            ->assertInertia(fn ($p) => $p->has('rows', 1));
        $this->actingAs($cashier)->get('/shifts?from='.now()->toDateString())
            ->assertInertia(fn ($p) => $p->has('rows', 0));
        $this->actingAs($cashier)->get("/shifts?from={$from}&to={$to}")
            ->assertInertia(fn ($p) => $p->has('rows', 1)->where('filters.from', $from));
    }
}
