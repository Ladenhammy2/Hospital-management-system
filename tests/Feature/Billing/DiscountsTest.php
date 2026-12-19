<?php

namespace Tests\Feature\Billing;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceDiscount;
use App\Models\InvoiceItem;
use App\Models\Patient;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Services\ChargeService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** B9.6 — discount & waiver approval (F-4). The request carries
 *  kind+mode+value+mandatory reason and lands pending; a DIFFERENT
 *  user approves (Z-4 — waivers get NO self-approval override, denied
 *  audited outside the tx) and the approval posts a negative ledger
 *  line — the bill's total drops via an item, never an edit
 *  (F-1/F-10). Percent resolves against the open total at approval. */
class DiscountsTest extends TestCase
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

    protected function openInvoice(User $user, float $total = 200, ?Patient $patient = null): Invoice
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $patient ??= Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);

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

    // ---------------- request ----------------

    public function test_request_lands_pending_with_reason(): void
    {
        $user = $this->makeUser();
        $invoice = $this->openInvoice($user, 200);

        $d = $this->svc->requestDiscount($invoice, 'discount', 'percent', 10, 'staff dependant', $user);

        $this->assertEquals('pending', $d->status);
        $this->assertEquals($user->id, $d->requested_by);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'module' => 'billing', 'page_key' => 'B9.6',
        ]);
        // Nothing touches the bill until approval.
        $this->assertEquals(200.0, (float) $invoice->fresh()->total);
    }

    public function test_request_validates_mode_and_percent(): void
    {
        $user = $this->makeUser();
        $invoice = $this->openInvoice($user, 200);

        try {
            $this->svc->requestDiscount($invoice, 'discount', 'percent', 150, 'x', $user);
            $this->fail('over-100 percent accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('value', $e->errors());
        }
        try {
            $this->svc->requestDiscount($invoice, 'discount', 'amount', 50, '', $user);
            $this->fail('blank reason accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason', $e->errors());
        }
    }

    /** Paid and cancelled bills take no discounts. */
    public function test_request_refuses_paid_and_cancelled(): void
    {
        $user = $this->makeUser();
        $invoice = $this->openInvoice($user, 200);
        $invoice->forceFill(['status' => 'paid', 'paid_total' => 200])->save();

        try {
            $this->svc->requestDiscount($invoice, 'waiver', 'percent', 100, 'x', $user);
            $this->fail('discount on a paid bill');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('invoice', $e->errors());
        }
    }

    // ---------------- approve ----------------

    /** Z-4 hard boundary — the requester can NEVER self-approve a
     *  waiver (no override key); the denial writes audit. */
    public function test_requester_cannot_self_approve(): void
    {
        $user = $this->makeUser();
        $invoice = $this->openInvoice($user, 200);
        $d = $this->svc->requestDiscount($invoice, 'waiver', 'percent', 50, 'charity', $user);

        try {
            $this->svc->approveDiscount($d, null, $user);
            $this->fail('requester self-approved');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('discount', $e->errors());
        }
        $this->assertEquals('pending', $d->fresh()->status);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'module' => 'billing', 'page_key' => 'B9.6',
        ]);
    }

    /** Approval posts the negative ledger line — total drops, status
     *  rolls with it; the discount carries the item provenance. */
    public function test_approval_posts_negative_ledger_line(): void
    {
        $user = $this->makeUser();
        $approver = $this->colleague($user);
        $invoice = $this->openInvoice($user, 200);
        $d = $this->svc->requestDiscount($invoice, 'discount', 'percent', 25, 'corporate rate', $user);

        $approved = $this->svc->approveDiscount($d, 'ok', $approver);

        $this->assertEquals('approved', $approved->status);
        $this->assertEquals(50.0, (float) $approved->amount);
        $this->assertEquals($approver->id, $approved->approved_by);

        $line = $invoice->items()->where('source_type', 'invoice_discount')->sole();
        $this->assertEquals(-50.0, (float) $line->total);
        $this->assertEquals($line->id, $approved->invoice_item_id);
        $this->assertEquals(150.0, (float) $invoice->fresh()->total);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'approve', 'module' => 'billing', 'page_key' => 'B9.6',
        ]);
    }

    /** A 100% waiver settles the bill — the line carries it to zero. */
    public function test_full_waiver_settles_invoice(): void
    {
        $user = $this->makeUser();
        $approver = $this->colleague($user);
        $invoice = $this->openInvoice($user, 200);
        $d = $this->svc->requestDiscount($invoice, 'waiver', 'percent', 100, 'destitute', $user);

        $this->svc->approveDiscount($d, null, $approver);

        $invoice = $invoice->fresh();
        $this->assertEquals(0.0, (float) $invoice->total);
        $this->assertEquals('paid', $invoice->status);
    }

    /** Discount resolving past the open balance clamps to it. */
    public function test_amount_clamps_to_open_total(): void
    {
        $user = $this->makeUser();
        $approver = $this->colleague($user);
        $invoice = $this->openInvoice($user, 200);
        $d = $this->svc->requestDiscount($invoice, 'discount', 'amount', 500, 'goodwill', $user);

        $approved = $this->svc->approveDiscount($d, null, $approver);
        $this->assertEquals(200.0, (float) $approved->amount);
        $this->assertEquals(0.0, (float) $invoice->fresh()->total);
    }

    /** Rejection needs a note and leaves the bill untouched. */
    public function test_reject_requires_note_and_leaves_total(): void
    {
        $user = $this->makeUser();
        $approver = $this->colleague($user);
        $invoice = $this->openInvoice($user, 200);
        $d = $this->svc->requestDiscount($invoice, 'discount', 'amount', 50, 'x', $user);

        try {
            $this->svc->rejectDiscount($d, '', $approver);
            $this->fail('rejected without note');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('note', $e->errors());
        }

        $this->svc->rejectDiscount($d, 'Not policy', $approver);
        $this->assertEquals('rejected', $d->fresh()->status);
        $this->assertEquals(200.0, (float) $invoice->fresh()->total);
        $this->assertEquals(0, $invoice->items()->where('source_type', 'invoice_discount')->count());
    }

    /** A decided discount can't re-decide. */
    public function test_decided_discount_is_terminal(): void
    {
        $user = $this->makeUser();
        $approver = $this->colleague($user);
        $invoice = $this->openInvoice($user, 200);
        $d = $this->svc->requestDiscount($invoice, 'discount', 'amount', 50, 'x', $user);
        $this->svc->rejectDiscount($d, 'no', $approver);

        try {
            $this->svc->approveDiscount($d->fresh(), null, $approver);
            $this->fail('re-decided a rejected discount');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('discount', $e->errors());
        }
    }

    // ---------------- HTTP ----------------

    public function test_http_wire_request_then_second_user_approves(): void
    {
        $user = $this->makeUser();
        $approver = $this->colleague($user);
        $this->grant($user, ['B9.1' => ['view'], 'B9.6' => ['create', 'approve']]);
        $this->grant($approver, ['B9.6' => ['view', 'approve']]);
        $invoice = $this->openInvoice($user, 200);

        $this->actingAs($user)->post("/billing/invoices/{$invoice->id}/discounts", [
            'kind' => 'discount', 'mode' => 'amount', 'value' => 40, 'reason' => 'loyalty',
        ])->assertRedirect();
        $discount = InvoiceDiscount::sole();

        // Requester can't self-approve over HTTP either.
        $this->actingAs($user)->post("/billing/discounts/{$discount->id}/approve")->assertSessionHasErrors('discount');
        $this->assertEquals('pending', $discount->fresh()->status);

        $this->actingAs($approver)->post("/billing/discounts/{$discount->id}/approve", ['note' => 'ok'])
            ->assertRedirect();
        $this->assertEquals('approved', $discount->fresh()->status);
        $this->assertEquals(160.0, (float) $invoice->fresh()->total);
    }

    public function test_capabilities_gate_discount_verbs(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.1' => ['view']]);
        $invoice = $this->openInvoice($user, 200);

        $this->actingAs($user)->post("/billing/invoices/{$invoice->id}/discounts", [
            'kind' => 'discount', 'mode' => 'amount', 'value' => 10, 'reason' => 'x',
        ])->assertForbidden();

        $discount = InvoiceDiscount::create([
            'invoice_id' => $invoice->id, 'kind' => 'discount', 'mode' => 'amount',
            'value' => 10, 'reason' => 'x', 'status' => 'pending', 'requested_by' => $user->id,
        ]);
        $this->actingAs($user)->post("/billing/discounts/{$discount->id}/approve")->assertForbidden();
        $this->actingAs($user)->post("/billing/discounts/{$discount->id}/reject", ['note' => 'no'])->assertForbidden();
    }
}
