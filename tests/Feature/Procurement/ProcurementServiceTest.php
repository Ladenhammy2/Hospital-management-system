<?php

namespace Tests\Feature\Procurement;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Drug;
use App\Models\GrnItem;
use App\Models\NumberSequence;
use App\Models\PharmacyBatch;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Services\PharmacyStockService;
use App\Services\ProcurementService;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** B10.1–B10.4 — the service battery: requisition lifecycle, Z-4/Z-5
 *  order approval, GRN posting through the locked receive path, the
 *  I-7 three-way match, and every denial audited outside the tx. */
class ProcurementServiceTest extends TestCase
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

    protected function grant(User $user, array $grants, ?float $limit = null): Role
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
                ['role_id' => $role->id, 'page_key' => $pageKey, 'limit_value' => $limit],
                collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                    ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
            ));
        }

        $user->forceFill(['primary_role_id' => $role->id])->save();

        return $role;
    }

    protected function store(User $user): Store
    {
        $store = Store::factory()->create([
            'store_type' => 'pharmacy', 'active' => true, 'allow_negative' => false,
        ]);
        $store->forceFill(['company_id' => $user->company_id])->save();
        $store->assignedUsers()->syncWithoutDetaching([$user->id]);

        return $store;
    }

    protected function supplier(User $user): Supplier
    {
        $supplier = new Supplier;
        $supplier->forceFill([
            'company_id' => $user->company_id,
            'code' => 'SUP'.fake()->unique()->numberBetween(100, 999),
            'name' => 'Acme Meds '.fake()->unique()->numberBetween(100, 999),
            'active' => true,
        ]);
        $supplier->save();

        return $supplier;
    }

    protected function drug(User $user, array $attrs = []): Drug
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return Drug::factory()->create(array_merge([
            'company_id' => $user->company_id, 'active' => true,
        ], $attrs));
    }

    /** Ready-to-receive PO: approved + sent, one line, qty 10 @ 5.00. */
    protected function approvedPo(User $user, Store $store, Supplier $supplier, Drug $drug, float $qty = 10, float $price = 5.0): PurchaseOrder
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $approver = $this->colleague($user);

        $po = $this->svc->createOrder($store, $supplier,
            [['drug_id' => $drug->id, 'quantity' => $qty, 'unit_price' => $price]],
            null, null, null, $user);
        $this->svc->submitOrder($po, $user);
        $this->svc->approveOrder($po, $approver);
        $this->svc->markSent($po, $user);

        return $po->fresh();
    }

    // ==================== B10.1 — requisitions ====================

    /** Full requisition lifecycle: draft → submitted → approved →
     *  converted once a PO is raised from it. */
    public function test_requisition_lifecycle_to_conversion(): void
    {
        $user = $this->makeUser();
        $approver = $this->colleague($user);
        $store = $this->store($user);
        $drug = $this->drug($user);
        $supplier = $this->supplier($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $req = $this->svc->createRequisition($store, $supplier,
            [['drug_id' => $drug->id, 'quantity' => 10]], '2027-01-10', 'monthly restock', $user);
        $this->assertSame('draft', $req->status);
        $this->assertSame($supplier->id, $req->supplier_id);
        $this->assertStringStartsWith('PRQ-', $req->requisition_number);

        $req = $this->svc->submitRequisition($req, $user);
        $this->assertSame('submitted', $req->status);

        $req = $this->svc->approveRequisition($req, $approver);
        $this->assertSame('approved', $req->status);
        $this->assertSame($approver->id, $req->approved_by);

        $po = $this->svc->createOrder($store, $supplier,
            [['drug_id' => $drug->id, 'quantity' => 10, 'unit_price' => 5]],
            $req, null, null, $user);
        $this->assertSame('converted', $req->fresh()->status);
        $this->assertSame($req->id, $po->purchase_requisition_id);
    }

    /** Z-4 — the requester cannot approve their own requisition;
     *  the denial must audit even though the action throws. */
    public function test_requester_cannot_self_approve_requisition(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $drug = $this->drug($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $req = $this->svc->createRequisition($store, $this->supplier($user), [['drug_id' => $drug->id, 'quantity' => 5]], null, null, $user);
        $this->svc->submitRequisition($req, $user);

        try {
            $this->svc->approveRequisition($req, $user);
            $this->fail('self-approval must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('approval', $e->errors());
        }

        $this->assertSame('submitted', $req->fresh()->status);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'page_key' => 'B10.1', 'user_id' => $user->id,
        ]);
    }

    /** Rejection needs a reason-bearing other user; status lands. */
    public function test_reject_requisition(): void
    {
        $user = $this->makeUser();
        $approver = $this->colleague($user);
        $store = $this->store($user);
        $drug = $this->drug($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $req = $this->svc->createRequisition($store, $this->supplier($user), [['drug_id' => $drug->id, 'quantity' => 5]], null, null, $user);
        $this->svc->submitRequisition($req, $user);
        $req = $this->svc->rejectRequisition($req, 'not budgeted this quarter', $approver);

        $this->assertSame('rejected', $req->status);
        $this->assertSame('not budgeted this quarter', $req->reject_reason);
    }

    /** Unapproved requisitions can't convert to orders. */
    public function test_unapproved_requisition_cannot_become_order(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $drug = $this->drug($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $req = $this->svc->createRequisition($store, $this->supplier($user), [['drug_id' => $drug->id, 'quantity' => 5]], null, null, $user);

        $this->expectException(ValidationException::class);
        $this->svc->createOrder($store, $this->supplier($user),
            [['drug_id' => $drug->id, 'quantity' => 5, 'unit_price' => 5]], $req, null, null, $user);
    }

    /** The requisition's supplier locks the PO — a different vendor
     *  on the order throws; supplierless drafts (reorder alerts)
     *  leave the choice open. */
    public function test_po_from_requisition_must_use_its_supplier(): void
    {
        $user = $this->makeUser();
        $approver = $this->colleague($user);
        $store = $this->store($user);
        $drug = $this->drug($user);
        $supplier = $this->supplier($user);
        $otherSupplier = $this->supplier($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $req = $this->svc->createRequisition($store, $supplier, [['drug_id' => $drug->id, 'quantity' => 5]], null, null, $user);
        $req = $this->svc->submitRequisition($req, $user);
        $req = $this->svc->approveRequisition($req, $approver);

        // Different supplier → refused.
        try {
            $this->svc->createOrder($store, $otherSupplier,
                [['drug_id' => $drug->id, 'quantity' => 5, 'unit_price' => 5]], $req, null, null, $user);
            $this->fail('supplier mismatch must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('supplier', $e->errors());
        }

        // The named supplier converts fine.
        $this->svc->createOrder($store, $supplier,
            [['drug_id' => $drug->id, 'quantity' => 5, 'unit_price' => 5]], $req, null, null, $user);

        // A supplierless requisition (reorder draft) carries no lock.
        $loose = $this->svc->createRequisition($store, null, [['drug_id' => $drug->id, 'quantity' => 5]], null, null, $user);
        $loose = $this->svc->submitRequisition($loose, $user);
        $loose = $this->svc->approveRequisition($loose, $approver);
        $po = $this->svc->createOrder($store, $otherSupplier,
            [['drug_id' => $drug->id, 'quantity' => 5, 'unit_price' => 5]], $loose, null, null, $user);
        $this->assertSame($otherSupplier->id, $po->supplier_id);
    }

    // ==================== B10.2 — orders ====================

    /** Total is derived by SUM — caller can't type it (F-10). */
    public function test_order_total_is_derived(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $drug = $this->drug($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $po = $this->svc->createOrder($store, $this->supplier($user), [
            ['drug_id' => $drug->id, 'quantity' => 10, 'unit_price' => 5.0],
            ['drug_id' => $drug->id, 'quantity' => 2, 'unit_price' => 7.5],
        ], null, '2027-02-01', null, $user);

        $this->assertSame(65.0, (float) $po->total);
        $this->assertStringStartsWith('PO-', $po->po_number);
    }

    /** Z-4 — the buyer can't approve their own spend; denial audits. */
    public function test_creator_cannot_approve_own_order(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $drug = $this->drug($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $po = $this->svc->createOrder($store, $this->supplier($user),
            [['drug_id' => $drug->id, 'quantity' => 10, 'unit_price' => 5]], null, null, null, $user);
        $this->svc->submitOrder($po, $user);

        try {
            $this->svc->approveOrder($po, $user);
            $this->fail('self-approval must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('approval', $e->errors());
        }

        $this->assertSame('pending_approval', $po->fresh()->status);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'page_key' => 'B10.2', 'user_id' => $user->id,
        ]);
    }

    /** Z-5 — an approver with a limit below the PO total is denied
     *  and audited; a different approver with headroom clears it. */
    public function test_approval_limit_enforced(): void
    {
        $user = $this->makeUser();
        $smallApprover = $this->colleague($user);
        $bigApprover = $this->colleague($user);
        $this->grant($smallApprover, ['B10.2' => ['approve']], limit: 100.0); // $150 PO
        $this->grant($bigApprover, ['B10.2' => ['approve']], limit: 500.0);
        $store = $this->store($user);
        $drug = $this->drug($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $po = $this->svc->createOrder($store, $this->supplier($user),
            [['drug_id' => $drug->id, 'quantity' => 30, 'unit_price' => 5]], null, null, null, $user);
        $this->svc->submitOrder($po, $user);

        try {
            $this->svc->approveOrder($po, $smallApprover);
            $this->fail('over-limit approval must throw');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('limit', $e->errors()['order'][0]);
        }
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'page_key' => 'B10.2', 'user_id' => $smallApprover->id,
        ]);

        $po = $this->svc->approveOrder($po, $bigApprover);
        $this->assertSame('approved', $po->status);
    }

    /** Audit finding — negative line values would derive a negative
     *  total that slips UNDER the Z-5 limit check. Reject outright. */
    public function test_order_rejects_non_positive_lines(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $drug = $this->drug($user);
        TenantContext::set($user->company_id, $user->branch_id);
        $supplier = $this->supplier($user);

        foreach ([
            ['drug_id' => $drug->id, 'quantity' => -5, 'unit_price' => 100],
            ['drug_id' => $drug->id, 'quantity' => 0, 'unit_price' => 10],
            ['drug_id' => $drug->id, 'quantity' => 5, 'unit_price' => -10],
        ] as $bad) {
            try {
                $this->svc->createOrder($store, $supplier, [$bad], null, null, null, $user);
                $this->fail('non-positive line must throw: '.json_encode($bad));
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('lines', $e->errors());
            }
        }
    }

    /** Cancel needs a reason and only works before any receipt. */
    public function test_cancel_order_rules(): void
    {
        $user = $this->makeUser();
        $approver = $this->colleague($user);
        $store = $this->store($user);
        $drug = $this->drug($user);
        $supplier = $this->supplier($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $po = $this->approvedPo($user, $store, $supplier, $drug);
        $po = $this->svc->cancelOrder($po, 'supplier out of stock', $user);
        $this->assertSame('cancelled', $po->status);
        $this->assertSame('supplier out of stock', $po->cancel_reason);

        // After a receipt, cancel is refused — return-to-supplier is the path.
        $po2 = $this->approvedPo($user, $store, $supplier, $drug);
        $item = $po2->items()->first();
        $this->svc->postGrn($po2, [[
            'po_item_id' => $item->id, 'qty_received' => 4, 'batch_no' => 'B-C1',
        ]], null, $user);

        $this->expectException(ValidationException::class);
        $this->svc->cancelOrder($po2->fresh(), 'too late', $user);
    }

    // ==================== B10.3 — GRN ====================

    /** The happy path end-to-end: batch created, movement linked to
     *  the GRN item, received_qty rolled, PO status rolled. */
    public function test_grn_posts_stock_and_rolls_po(): void
    {
        $user = $this->makeUser();
        $approver = $this->colleague($user);
        $store = $this->store($user);
        $drug = $this->drug($user);
        $supplier = $this->supplier($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $po = $this->approvedPo($user, $store, $supplier, $drug, qty: 10, price: 5.0);
        $item = $po->items()->first();

        // Partial receipt → part_received.
        $grn = $this->svc->postGrn($po, [[
            'po_item_id' => $item->id, 'qty_received' => 6,
            'batch_no' => 'B-100', 'expires_at' => '2028-05-01', 'unit_cost' => 4.8,
        ]], 'first delivery', $user);

        $this->assertStringStartsWith('GRN-', $grn->grn_number);
        $this->assertSame('posted', $grn->status);

        $grnItem = $grn->items()->first();
        $this->assertSame(6.0, (float) $grnItem->qty_received);
        $this->assertNotNull($grnItem->pharmacy_stock_movement_id);

        // The stock side really posted: batch exists with supplier + cost,
        // and its ledger balance is the receipt (I-1 — no qty column).
        $batch = PharmacyBatch::where('store_id', $store->id)->where('batch_no', 'B-100')->sole();
        $this->assertSame(6.0, $batch->balance());
        $this->assertSame($supplier->id, $batch->supplier_id);

        // Movement provenance — source_type grn_item, linked back.
        $this->assertDatabaseHas('pharmacy_stock_movements', [
            'id' => $grnItem->pharmacy_stock_movement_id,
            'type' => 'receipt', 'source_type' => 'grn_item', 'source_id' => $grnItem->id,
        ]);

        $po = $po->fresh();
        $this->assertSame('part_received', $po->status);
        $this->assertSame(6.0, (float) $item->fresh()->received_qty);

        // Remaining 4 → fully received.
        $this->svc->postGrn($po, [[
            'po_item_id' => $item->id, 'qty_received' => 4,
            'batch_no' => 'B-100', 'expires_at' => '2028-05-01',
        ]], null, $user);
        $this->assertSame('received', $po->fresh()->status);
    }

    /** Over-receipt is strict — amend the PO, don't silently overstock. */
    public function test_grn_rejects_over_receipt(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $drug = $this->drug($user);
        $supplier = $this->supplier($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $po = $this->approvedPo($user, $store, $supplier, $drug, qty: 10);
        $item = $po->items()->first();

        $this->expectException(ValidationException::class);
        $this->svc->postGrn($po, [[
            'po_item_id' => $item->id, 'qty_received' => 11, 'batch_no' => 'B-X',
        ]], null, $user);
    }

    /** Rejected quantities demand a reason (I-5 family). */
    public function test_grn_rejected_qty_requires_reason(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $drug = $this->drug($user);
        $supplier = $this->supplier($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $po = $this->approvedPo($user, $store, $supplier, $drug, qty: 10);
        $item = $po->items()->first();

        try {
            $this->svc->postGrn($po, [[
                'po_item_id' => $item->id, 'qty_received' => 0, 'qty_rejected' => 3,
            ]], null, $user);
            $this->fail('reject without reason must throw');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('reject reason', $e->errors()['lines'][0]);
        }
    }

    /** Draft / still-pending orders can't receive. */
    public function test_grn_refuses_non_receivable_order(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $drug = $this->drug($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $po = $this->svc->createOrder($store, $this->supplier($user),
            [['drug_id' => $drug->id, 'quantity' => 10, 'unit_price' => 5]], null, null, null, $user);
        $item = $po->items()->first();

        $this->expectException(ValidationException::class);
        $this->svc->postGrn($po, [[
            'po_item_id' => $item->id, 'qty_received' => 5, 'batch_no' => 'B1',
        ]], null, $user);
    }

    /** I-9 — a user not assigned to the PO's store can't receive;
     *  the denial audits outside the transaction. */
    public function test_grn_denies_unassigned_receiver(): void
    {
        $user = $this->makeUser();
        $outsider = $this->colleague($user);
        $store = $this->store($user); // assigned to $user only
        $drug = $this->drug($user);
        $supplier = $this->supplier($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $po = $this->approvedPo($user, $store, $supplier, $drug);
        $item = $po->items()->first();

        try {
            $this->svc->postGrn($po, [[
                'po_item_id' => $item->id, 'qty_received' => 5, 'batch_no' => 'B1',
            ]], null, $outsider);
            $this->fail('unassigned receiver must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('store', $e->errors());
        }

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'page_key' => 'B10.3', 'user_id' => $outsider->id,
        ]);
        $this->assertSame(0, GrnItem::count());
    }

    /** A controlled drug received via GRN posts the I-10 register
     *  hook for free — same locked receive path. */
    public function test_grn_on_controlled_drug_writes_register(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $drug = $this->drug($user, ['controlled' => true]);
        $supplier = $this->supplier($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $po = $this->approvedPo($user, $store, $supplier, $drug, qty: 5);
        $item = $po->items()->first();
        $this->svc->postGrn($po, [[
            'po_item_id' => $item->id, 'qty_received' => 5, 'batch_no' => 'B-C',
        ]], null, $user);

        $this->assertDatabaseHas('controlled_drug_register', ['drug_id' => $drug->id]);
    }

    // ==================== B10.4 — supplier invoice / I-7 match ====================

    /** Exact match: invoiced qty = GRN-received qty, price = PO price. */
    public function test_invoice_exact_match(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $drug = $this->drug($user);
        $supplier = $this->supplier($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $po = $this->approvedPo($user, $store, $supplier, $drug, qty: 10, price: 5.0);
        $item = $po->items()->first();
        $this->svc->postGrn($po, [[
            'po_item_id' => $item->id, 'qty_received' => 10, 'batch_no' => 'B1',
        ]], null, $user);

        $inv = $this->svc->enterInvoice($supplier, 'SUP-INV-900', '2027-01-15', $po, [
            ['purchase_order_item_id' => $item->id, 'drug_id' => $drug->id,
                'quantity' => 10, 'unit_price' => 5.0],
        ], $user);

        $this->assertSame('matched', $inv->status);
        $this->assertSame(50.0, (float) $inv->total);
        $this->assertSame('matched', $inv->items()->first()->match_status);
        $this->assertStringStartsWith('SINV-', $inv->sinv_number);
    }

    /** Quantity drift → variance; a DIFFERENT user confirms it (Z-4)
     *  and the invoice clears to matched. */
    public function test_invoice_variance_and_confirmation(): void
    {
        $user = $this->makeUser();
        $confirmer = $this->colleague($user);
        $store = $this->store($user);
        $drug = $this->drug($user);
        $supplier = $this->supplier($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $po = $this->approvedPo($user, $store, $supplier, $drug, qty: 10, price: 5.0);
        $item = $po->items()->first();
        $this->svc->postGrn($po, [[
            'po_item_id' => $item->id, 'qty_received' => 10, 'batch_no' => 'B1',
        ]], null, $user);

        // Supplier billed 12 but we received 10 → qty_variance.
        $inv = $this->svc->enterInvoice($supplier, 'SUP-INV-901', '2027-01-15', $po, [
            ['purchase_order_item_id' => $item->id, 'drug_id' => $drug->id,
                'quantity' => 12, 'unit_price' => 5.0],
        ], $user);
        $this->assertSame('variance', $inv->status);
        $this->assertSame('qty_variance', $inv->items()->first()->match_status);
        $this->assertNotEmpty($inv->match_detail);

        $inv = $this->svc->confirmVariance($inv, $confirmer);
        $this->assertSame('matched', $inv->status);
        $this->assertSame($confirmer->id, $inv->confirmed_by);
    }

    /** Price drift → price_variance verdict. */
    public function test_invoice_price_variance(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $drug = $this->drug($user);
        $supplier = $this->supplier($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $po = $this->approvedPo($user, $store, $supplier, $drug, qty: 10, price: 5.0);
        $item = $po->items()->first();
        $this->svc->postGrn($po, [[
            'po_item_id' => $item->id, 'qty_received' => 10, 'batch_no' => 'B1',
        ]], null, $user);

        $inv = $this->svc->enterInvoice($supplier, 'SUP-INV-902', '2027-01-15', $po, [
            ['purchase_order_item_id' => $item->id, 'drug_id' => $drug->id,
                'quantity' => 10, 'unit_price' => 5.6], // supplier raised the price
        ], $user);

        $this->assertSame('variance', $inv->status);
        $this->assertSame('price_variance', $inv->items()->first()->match_status);
    }

    /** Z-4 — the invoice enterer can't confirm their own variance. */
    public function test_variance_self_confirmation_denied_and_audited(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $drug = $this->drug($user);
        $supplier = $this->supplier($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $po = $this->approvedPo($user, $store, $supplier, $drug, qty: 10, price: 5.0);
        $item = $po->items()->first();
        $this->svc->postGrn($po, [[
            'po_item_id' => $item->id, 'qty_received' => 10, 'batch_no' => 'B1',
        ]], null, $user);

        $inv = $this->svc->enterInvoice($supplier, 'SUP-INV-903', '2027-01-15', $po, [
            ['purchase_order_item_id' => $item->id, 'drug_id' => $drug->id,
                'quantity' => 12, 'unit_price' => 5.0],
        ], $user);

        try {
            $this->svc->confirmVariance($inv, $user);
            $this->fail('self-confirmation must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('approval', $e->errors());
        }

        $this->assertSame('variance', $inv->fresh()->status);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'page_key' => 'B10.4', 'user_id' => $user->id,
        ]);
    }

    /** An invoice line not on the PO flags 'unmatched' — supplier
     *  billing things never ordered is a visible variance, not silent. */
    public function test_invoice_line_off_po_is_unmatched(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $drug = $this->drug($user);
        $other = $this->drug($user);
        $supplier = $this->supplier($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $po = $this->approvedPo($user, $store, $supplier, $drug, qty: 10);
        $item = $po->items()->first();
        $this->svc->postGrn($po, [[
            'po_item_id' => $item->id, 'qty_received' => 10, 'batch_no' => 'B1',
        ]], null, $user);

        $inv = $this->svc->enterInvoice($supplier, 'SUP-INV-904', '2027-01-15', $po, [
            ['purchase_order_item_id' => $item->id, 'drug_id' => $drug->id,
                'quantity' => 10, 'unit_price' => 5.0],
            ['drug_id' => $other->id, 'quantity' => 3, 'unit_price' => 9.0], // not ordered
        ], $user);

        $this->assertSame('variance', $inv->status);
        $this->assertSame('unmatched', $inv->items()->where('drug_id', $other->id)->first()->match_status);
    }

    /** Invoice supplier must equal the PO supplier. */
    public function test_invoice_supplier_must_match_po(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $drug = $this->drug($user);
        $supplier = $this->supplier($user);
        $otherSupplier = $this->supplier($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $po = $this->approvedPo($user, $store, $supplier, $drug);

        $this->expectException(ValidationException::class);
        $this->svc->enterInvoice($otherSupplier, 'WRONG-1', '2027-01-15', $po, [
            ['drug_id' => $drug->id, 'quantity' => 1, 'unit_price' => 5],
        ], $user);
    }

    // ==================== store resolution (I-9) ====================

    /** storeFor resolves only assigned stores; foreign ones audit-deny. */
    public function test_store_for_denies_unassigned_store(): void
    {
        $user = $this->makeUser();
        $mine = $this->store($user);
        $other = Store::factory()->create(['store_type' => 'pharmacy', 'active' => true]);
        $other->forceFill(['company_id' => $user->company_id])->save();
        TenantContext::set($user->company_id, $user->branch_id);

        $this->assertSame($mine->id, $this->svc->storeFor($user)->id);
        $this->assertSame($mine->id, $this->svc->storeFor($user, $mine->id)->id);

        try {
            $this->svc->storeFor($user, $other->id);
            $this->fail('unassigned store must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('store', $e->errors());
        }
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'page_key' => 'B10.1', 'user_id' => $user->id,
        ]);
    }

    // ==================== A8.3↔B10 — reference cost write-back ====================

    /** Option B — a GRN receipt refreshes the catalogue cost_price to
     *  the landed cost: the receiver's explicit cost when given, the
     *  agreed PO price otherwise — batch, GRN item and catalogue all
     *  carry the same truth. */
    public function test_grn_receipt_refreshes_the_reference_cost(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $drug = $this->drug($user);
        $supplier = $this->supplier($user);
        TenantContext::set($user->company_id, $user->branch_id);

        $po = $this->approvedPo($user, $store, $supplier, $drug, qty: 10, price: 5.0);
        $item = $po->items()->first();

        // Explicit receipt cost wins.
        $this->svc->postGrn($po, [[
            'po_item_id' => $item->id, 'qty_received' => 4,
            'batch_no' => 'B-1', 'unit_cost' => 4.8,
        ]], null, $user);
        $this->assertSame(4.8, (float) $drug->fresh()->cost_price);
        $this->assertSame(4.8, (float) PharmacyBatch::where('batch_no', 'B-1')->sole()->unit_cost);

        // No cost on the GRN line → the PO price is the landed cost
        // (and it lands on the batch too, not just the GRN item).
        $this->svc->postGrn($po, [[
            'po_item_id' => $item->id, 'qty_received' => 6, 'batch_no' => 'B-2',
        ]], null, $user);
        $this->assertSame(5.0, (float) $drug->fresh()->cost_price);
        $this->assertSame(5.0, (float) PharmacyBatch::where('batch_no', 'B-2')->sole()->unit_cost);
        $this->assertSame(5.0, (float) GrnItem::where('batch_no', 'B-2')->sole()->unit_cost);

        // The write-back is audited under the GRN page key.
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B10.3',
            'record_type' => Drug::class, 'record_id' => $drug->id,
        ]);
    }

    /** A manual B8.6 receipt at a cost refreshes the reference too —
     *  the stock page is the other place prices enter the system. */
    public function test_manual_receipt_refreshes_the_reference_cost(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $drug = $this->drug($user);
        TenantContext::set($user->company_id, $user->branch_id);

        app(PharmacyStockService::class)->receive($store, $drug, [
            'quantity' => 8, 'batch_no' => 'M-1', 'unit_cost' => 7.25,
        ], $user);

        $this->assertSame(7.25, (float) $drug->fresh()->cost_price);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B8.6',
            'record_type' => Drug::class, 'record_id' => $drug->id,
        ]);

        // A receipt with no cost typed leaves the reference alone.
        app(PharmacyStockService::class)->receive($store, $drug, [
            'quantity' => 2, 'batch_no' => 'M-2',
        ], $user);
        $this->assertSame(7.25, (float) $drug->fresh()->cost_price);
    }

    /** transfer_in carries the SOURCE batch's old cost — custody moved,
     *  nothing was purchased, so the reference must not move. */
    public function test_transfer_in_does_not_refresh_the_reference_cost(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        $drug = $this->drug($user, ['cost_price' => 4.0]);
        TenantContext::set($user->company_id, $user->branch_id);

        DB::transaction(function () use ($store, $drug, $user) {
            $locked = Store::whereKey($store->id)->lockForUpdate()->firstOrFail();
            app(PharmacyStockService::class)->receiveLocked($locked, $drug, [
                'quantity' => 5, 'batch_no' => 'T-1', 'unit_cost' => 9.0,
            ], $user, 'transfer_in');
        });

        $this->assertSame(4.0, (float) $drug->fresh()->cost_price);
        // The destination batch still keeps its carried cost.
        $this->assertSame(9.0, (float) PharmacyBatch::where('batch_no', 'T-1')->sole()->unit_cost);
    }
}
