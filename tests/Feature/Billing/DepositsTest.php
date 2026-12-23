<?php

namespace Tests\Feature\Billing;

use App\Models\Branch;
use App\Models\Company;
use App\Models\DepositApplication;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Patient;
use App\Models\PatientDeposit;
use App\Models\Payment;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Services\CashierShiftService;
use App\Services\ChargeService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** B9.11 — deposits & advances. Collection binds the collector's open
 *  shift (F-6), `client_ref` replays (F-5), the balance derives from
 *  application legs (F-10). Applying mints a real `deposit`-method RCP
 *  receipt bound to the APPLIER's shift — the receipt vocabulary stays
 *  honest. Reversal is a second-user status change on untouched money
 *  (F-1/Z-4); applied money unwinds via the receipt reversal. */
class DepositsTest extends TestCase
{
    use RefreshDatabase;

    protected ChargeService $svc;
    protected CashierShiftService $shifts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = app(ChargeService::class);
        $this->shifts = app(CashierShiftService::class);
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

    protected function till(User $user): void
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $this->shifts->openShift($user, 100);
    }

    protected function patient(User $user): Patient
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
    }

    protected function openInvoice(User $user, float $total, Patient $patient): Invoice
    {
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

    // ---------------- collect ----------------

    /** F-6 — no open till, no deposit. */
    public function test_collect_requires_an_open_shift(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);

        try {
            $this->svc->collectDeposit($patient, 500, 'cash', $user);
            $this->fail('deposit collected without a till');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('shift', $e->errors());
        }
    }

    public function test_collect_posts_numbered_deposit_bound_to_shift(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $this->till($user);

        $d = $this->svc->collectDeposit($patient, 500, 'cash', $user);

        $this->assertStringStartsWith('DEP-', $d->deposit_number);
        $this->assertEquals('posted', $d->status);
        $this->assertEquals(500.0, $d->remaining());
        $this->assertNotNull($d->cashier_shift_id);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'module' => 'billing', 'page_key' => 'B9.11',
        ]);
    }

    /** V-8 — a retried submit replays the same row. */
    public function test_client_ref_replays_the_same_deposit(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $this->till($user);

        $a = $this->svc->collectDeposit($patient, 500, 'cash', $user, null, 'ref-1');
        $b = $this->svc->collectDeposit($patient, 500, 'cash', $user, null, 'ref-1');

        $this->assertEquals($a->id, $b->id);
        $this->assertEquals(1, PatientDeposit::count());
    }

    /** Reference-required methods refuse a blank reference. */
    public function test_reference_required_methods(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $this->till($user);

        try {
            $this->svc->collectDeposit($patient, 500, 'mobile', $user);
            $this->fail('mobile deposit without reference');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reference', $e->errors());
        }
    }

    // ---------------- apply ----------------

    /** Applying mints a real RCP receipt (method 'deposit'), posts the
     *  application leg, rolls the invoice, and exhausts the deposit. */
    public function test_apply_mints_deposit_receipt_and_settles_invoice(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $this->till($user);
        $invoice = $this->openInvoice($user, 300, $patient);
        $deposit = $this->svc->collectDeposit($patient, 500, 'cash', $user);

        $application = $this->svc->applyDeposit($deposit, $invoice, 300, $user);

        $receipt = Payment::sole();
        $this->assertStringStartsWith('RCP-', $receipt->receipt_number);
        $this->assertEquals('deposit', $receipt->method);
        $this->assertEquals($deposit->deposit_number, $receipt->reference);
        $this->assertEquals($receipt->id, $application->payment_id);

        $invoice = $invoice->fresh();
        $this->assertEquals(300.0, (float) $invoice->paid_total);
        $this->assertEquals('paid', $invoice->status);

        $deposit = $deposit->fresh();
        $this->assertEquals(200.0, $deposit->remaining());
        $this->assertEquals('posted', $deposit->status);
    }

    public function test_apply_exhausts_the_deposit(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $this->till($user);
        $invoice = $this->openInvoice($user, 500, $patient);
        $deposit = $this->svc->collectDeposit($patient, 500, 'cash', $user);

        $this->svc->applyDeposit($deposit, $invoice, 500, $user);
        $this->assertEquals('exhausted', $deposit->fresh()->status);
    }

    /** Guards: over-remaining, over-due, wrong patient, non-open. */
    public function test_apply_guards(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $other = $this->patient($user);
        $this->till($user);
        $deposit = $this->svc->collectDeposit($patient, 100, 'cash', $user);
        $invoice = $this->openInvoice($user, 300, $patient);
        $foreign = $this->openInvoice($user, 100, $other);

        try {
            $this->svc->applyDeposit($deposit, $invoice, 150, $user);
            $this->fail('over-remaining applied');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->errors());
        }
        try {
            $this->svc->applyDeposit($deposit, $foreign, 50, $user);
            $this->fail('cross-patient applied');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('deposit', $e->errors());
        }

        $this->svc->applyDeposit($deposit, $invoice, 100, $user);
        $this->assertEquals('exhausted', $deposit->fresh()->status);
        try {
            $this->svc->applyDeposit($deposit->fresh(), $invoice, 10, $user);
            $this->fail('applied an exhausted deposit');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('deposit', $e->errors());
        }
    }

    /** Applying also needs the applier's open till (F-6 — the minted
     *  receipt binds it). */
    public function test_apply_requires_open_shift(): void
    {
        $collector = $this->makeUser();
        $applier = $this->colleague($collector); // no till
        $patient = $this->patient($collector);
        $this->till($collector);
        $deposit = $this->svc->collectDeposit($patient, 100, 'cash', $collector);
        $invoice = $this->openInvoice($collector, 100, $patient);

        try {
            $this->svc->applyDeposit($deposit, $invoice, 50, $applier);
            $this->fail('applied without a till');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('shift', $e->errors());
        }
    }

    // ---------------- reverse ----------------

    /** Z-4: the collector can't reverse their own deposit — denied
     *  audited outside the tx. */
    public function test_collector_cannot_self_reverse(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $this->till($user);
        $deposit = $this->svc->collectDeposit($patient, 100, 'cash', $user);

        try {
            $this->svc->reverseDeposit($deposit, 'x', $user);
            $this->fail('collector self-reversed');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('deposit', $e->errors());
        }
        $this->assertEquals('posted', $deposit->fresh()->status);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'module' => 'billing', 'page_key' => 'B9.11',
        ]);
    }

    public function test_second_user_reverses_untouched_deposit(): void
    {
        $collector = $this->makeUser();
        $reverser = $this->colleague($collector);
        $patient = $this->patient($collector);
        $this->till($collector);
        $deposit = $this->svc->collectDeposit($patient, 100, 'cash', $collector);

        $this->svc->reverseDeposit($deposit, 'taken in error', $reverser);

        $deposit = $deposit->fresh();
        $this->assertEquals('reversed', $deposit->status);
        $this->assertEquals($reverser->id, $deposit->reversed_by);
    }

    /** Money already applied can't unwind here — the receipt reverses. */
    public function test_applied_deposit_cannot_reverse(): void
    {
        $collector = $this->makeUser();
        $reverser = $this->colleague($collector);
        $patient = $this->patient($collector);
        $this->till($collector);
        $deposit = $this->svc->collectDeposit($patient, 200, 'cash', $collector);
        $invoice = $this->openInvoice($collector, 100, $patient);
        $this->svc->applyDeposit($deposit, $invoice, 100, $collector);

        try {
            $this->svc->reverseDeposit($deposit->fresh(), 'x', $reverser);
            $this->fail('reversed an applied deposit');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('deposit', $e->errors());
        }
    }

    // ---------------- HTTP ----------------

    public function test_http_collect_apply_and_reverse(): void
    {
        $collector = $this->makeUser();
        $reverser = $this->colleague($collector);
        $this->grant($collector, ['B9.11' => ['view', 'create', 'edit'], 'B9.1' => ['view']]);
        $this->grant($reverser, ['B9.11' => ['view', 'void']]);
        $patient = $this->patient($collector);
        $this->till($collector);
        $invoice = $this->openInvoice($collector, 150, $patient);

        $this->actingAs($collector)->get('/billing/deposits')->assertOk();

        $this->actingAs($collector)->post('/billing/deposits', [
            'patient_id' => $patient->id, 'amount' => 200, 'method' => 'cash',
        ])->assertRedirect();
        $deposit = PatientDeposit::sole();
        $this->assertEquals('posted', $deposit->status);

        $this->actingAs($collector)->post("/billing/deposits/{$deposit->id}/apply", [
            'invoice_id' => $invoice->id, 'amount' => 150,
        ])->assertRedirect();
        $this->assertEquals('paid', $invoice->fresh()->status);
        $this->assertEquals(1, DepositApplication::count());

        // Applied → reverse refuses.
        $this->actingAs($reverser)->post("/billing/deposits/{$deposit->id}/reverse", [
            'reason' => 'undo',
        ])->assertSessionHasErrors('deposit');

        // A fresh untouched deposit reverses for the second user.
        $this->actingAs($collector)->post('/billing/deposits', [
            'patient_id' => $patient->id, 'amount' => 50, 'method' => 'cash',
        ])->assertRedirect();
        $fresh = PatientDeposit::orderByDesc('id')->first();
        $this->actingAs($reverser)->post("/billing/deposits/{$fresh->id}/reverse", [
            'reason' => 'mistaken capture',
        ])->assertRedirect();
        $this->assertEquals('reversed', $fresh->fresh()->status);
    }

    public function test_capabilities_gate_deposit_verbs(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.11' => ['view']]);
        $patient = $this->patient($user);
        $this->till($user);

        $this->actingAs($user)->post('/billing/deposits', [
            'patient_id' => $patient->id, 'amount' => 100, 'method' => 'cash',
        ])->assertForbidden();
    }

    /** The register takes an optional from/to window on received_at. */
    public function test_index_honours_a_date_range(): void
    {
        $collector = $this->makeUser();
        $this->grant($collector, ['B9.11' => ['view', 'create']]);
        $patient = $this->patient($collector);
        $this->till($collector);

        $this->actingAs($collector)->post('/billing/deposits', [
            'patient_id' => $patient->id, 'amount' => 200, 'method' => 'cash',
        ])->assertRedirect();
        $deposit = PatientDeposit::sole();
        $deposit->received_at = now()->subDays(6);
        $deposit->save();

        $from = now()->subDays(7)->toDateString();
        $to = now()->subDays(5)->toDateString();

        $this->actingAs($collector)->get('/billing/deposits?status=posted')
            ->assertInertia(fn ($p) => $p->has('rows', 1));
        $this->actingAs($collector)->get('/billing/deposits?status=posted&from='.now()->toDateString())
            ->assertInertia(fn ($p) => $p->has('rows', 0));
        $this->actingAs($collector)->get("/billing/deposits?status=posted&from={$from}&to={$to}")
            ->assertInertia(fn ($p) => $p->has('rows', 1)->where('filters.from', $from));
    }
}
