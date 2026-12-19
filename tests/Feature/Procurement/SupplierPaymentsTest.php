<?php

namespace Tests\Feature\Procurement;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Drug;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Services\ProcurementService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** B10.4 — supplier payments: the cash-out leg. Only matched invoices
 *  pay; overpay/zero/guard rails reject; client_ref replays (V-8);
 *  reversal is a second user with a mandatory reason (Z-4/F-1). */
class SupplierPaymentsTest extends TestCase
{
    use RefreshDatabase;

    protected ProcurementService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = app(ProcurementService::class);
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

    /** A matched invoice for $total: supplier bill entered + matched
     *  against a fully-received PO. */
    protected function matchedInvoice(User $user, float $total = 100.0): SupplierInvoice
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $store = Store::factory()->create(['store_type' => 'pharmacy', 'active' => true]);
        $store->forceFill(['company_id' => $user->company_id])->save();
        $store->assignedUsers()->syncWithoutDetaching([$user->id]);
        $supplier = new Supplier;
        $supplier->forceFill([
            'company_id' => $user->company_id,
            'code' => 'SUP'.fake()->unique()->numberBetween(100, 999),
            'name' => 'Acme '.fake()->unique()->numberBetween(100, 999),
            'active' => true,
        ]);
        $supplier->save();
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        $approver = $this->colleague($user);

        $po = $this->svc->createOrder($store, $supplier,
            [['drug_id' => $drug->id, 'quantity' => 1, 'unit_price' => $total]], null, null, null, $user);
        $this->svc->submitOrder($po, $user);
        $this->svc->approveOrder($po, $approver);
        $po = $po->fresh();
        $item = $po->items()->first();
        $this->svc->postGrn($po, [[
            'po_item_id' => $item->id, 'qty_received' => 1, 'batch_no' => 'B-P1',
        ]], null, $user);

        return $this->svc->enterInvoice($supplier, 'SUP-PAY-'.fake()->unique()->numberBetween(100, 999),
            '2027-02-01', $po, [[
                'purchase_order_item_id' => $item->id, 'drug_id' => $drug->id,
                'quantity' => 1, 'unit_price' => $total,
            ]], $user);
    }

    // ---------------- happy path ----------------

    /** Full settlement: SPAY minted, invoice flips to paid. */
    public function test_full_payment_settles_invoice(): void
    {
        $user = $this->makeUser();
        $inv = $this->matchedInvoice($user, 100.0);
        $this->assertSame('matched', $inv->status);

        $pmt = $this->svc->payInvoice($inv, 100.0, 'bank', 'TRX-9', null, $user);

        $this->assertStringStartsWith('SPAY-', $pmt->payment_number);
        $this->assertSame('posted', $pmt->status);
        $inv = $inv->fresh();
        $this->assertSame('paid', $inv->status);
        $this->assertSame(100.0, (float) $inv->paid_total);
        $this->assertSame(0.0, $inv->balanceDue());
    }

    /** Partial payments keep the invoice matched until covered. */
    public function test_partial_payments_roll_to_paid(): void
    {
        $user = $this->makeUser();
        $inv = $this->matchedInvoice($user, 100.0);

        $this->svc->payInvoice($inv, 60.0, 'cash', null, null, $user);
        $this->assertSame('matched', $inv->fresh()->status);
        $this->assertSame(60.0, (float) $inv->fresh()->paid_total);

        $this->svc->payInvoice($inv, 40.0, 'cheque', 'CHQ-22', null, $user);
        $this->assertSame('paid', $inv->fresh()->status);
    }

    // ---------------- guards ----------------

    /** pending_match / variance / overpay / zero all reject. */
    public function test_payment_guards(): void
    {
        $user = $this->makeUser();
        TenantContext::set($user->company_id, $user->branch_id);
        $supplier = new Supplier;
        $supplier->forceFill(['company_id' => $user->company_id, 'code' => 'SX', 'name' => 'Solo Supp']);
        $supplier->save();

        // A free (no-PO) invoice lands 'variance' — unpayable until confirmed.
        $pending = $this->svc->enterInvoice($supplier, 'NV-1', '2027-01-01', null, [
            ['drug_id' => Drug::factory()->create(['company_id' => $user->company_id])->id,
                'quantity' => 1, 'unit_price' => 50],
        ], $user);
        $this->assertSame('variance', $pending->status);
        try {
            $this->svc->payInvoice($pending, 50.0, 'cash', null, null, $user);
            $this->fail('variance invoice must not accept payments');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('invoice', $e->errors());
        }

        $inv = $this->matchedInvoice($user, 100.0);
        foreach ([101.0, 0.0, -5.0] as $bad) {
            try {
                $this->svc->payInvoice($inv, $bad, 'cash', null, null, $user);
                $this->fail("amount {$bad} must throw");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('amount', $e->errors());
            }
        }

        // Bank transfer needs a reference.
        try {
            $this->svc->payInvoice($inv, 50.0, 'bank', null, null, $user);
            $this->fail('bank payment needs a reference');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reference', $e->errors());
        }
    }

    /** V-8 — a retried submit returns the original payment row. */
    public function test_client_ref_replay(): void
    {
        $user = $this->makeUser();
        $inv = $this->matchedInvoice($user, 100.0);

        $first = $this->svc->payInvoice($inv, 40.0, 'cash', null, 'ref-abc', $user);
        $second = $this->svc->payInvoice($inv, 40.0, 'cash', null, 'ref-abc', $user);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, SupplierPayment::count());
        $this->assertSame(40.0, (float) $inv->fresh()->paid_total);
    }

    // ---------------- reversal ----------------

    /** Reversal flips a paid invoice back to matched and re-opens it. */
    public function test_reversal_reopens_invoice(): void
    {
        $user = $this->makeUser();
        $other = $this->colleague($user);
        $inv = $this->matchedInvoice($user, 100.0);
        $pmt = $this->svc->payInvoice($inv, 100.0, 'cash', null, null, $user);
        $this->assertSame('paid', $inv->fresh()->status);

        $this->svc->reverseSupplierPayment($pmt, 'duplicate wire sent', $other);

        $inv = $inv->fresh();
        $this->assertSame('matched', $inv->status);
        $this->assertSame(0.0, (float) $inv->paid_total);
        $this->assertSame('reversed', $pmt->fresh()->status);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'void', 'page_key' => 'B10.4',
        ]);
    }

    /** Z-4 — the payer can't reverse their own payment; the denial
     *  audits even though the action throws. */
    public function test_self_reversal_denied_and_audited(): void
    {
        $user = $this->makeUser();
        $inv = $this->matchedInvoice($user, 100.0);
        $pmt = $this->svc->payInvoice($inv, 100.0, 'cash', null, null, $user);

        try {
            $this->svc->reverseSupplierPayment($pmt, 'oops', $user);
            $this->fail('self-reversal must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payment', $e->errors());
        }

        $this->assertSame('posted', $pmt->fresh()->status);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'page_key' => 'B10.4', 'user_id' => $user->id,
        ]);
    }

    // ---------------- HTTP ----------------

    /** The pay/reverse endpoints are gated per-capability. */
    public function test_http_pay_and_reverse_capabilities(): void
    {
        $payer = $this->makeUser();
        $this->grant($payer, ['B10.4' => ['view', 'create']]);
        $viewer = $this->colleague($payer);
        $this->grant($viewer, ['B10.4' => ['view']]);
        $inv = $this->matchedInvoice($payer, 80.0);

        $this->actingAs($viewer)->post("/procurement/invoices/{$inv->id}/pay", [
            'amount' => 80, 'method' => 'cash',
        ])->assertForbidden();

        $this->actingAs($payer)->post("/procurement/invoices/{$inv->id}/pay", [
            'amount' => 80, 'method' => 'cash', 'client_ref' => 'x1',
        ])->assertRedirect();
        $this->assertSame('paid', $inv->fresh()->status);

        $pmt = SupplierPayment::sole();
        $this->actingAs($payer)->post("/procurement/supplier-payments/{$pmt->id}/reverse", [
            'reason' => 'mistake',
        ])->assertForbidden(); // payer lacks void cap
    }

    /** The show page renders match + payment state. */
    public function test_invoice_show_page(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B10.4' => ['view', 'create']]);
        $inv = $this->matchedInvoice($user, 60.0);
        $this->svc->payInvoice($inv, 25.0, 'cash', null, null, $user);

        $this->actingAs($user)->get("/procurement/invoices/{$inv->id}")
            ->assertOk()
            ->assertInertia(fn ($p) => $p
                ->component('Procurement/SupplierInvoiceShow')
                ->has('items', 1)
                ->has('payments', 1)
                ->where('invoice.due', 35));
    }
}
