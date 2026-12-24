<?php

namespace Tests\Feature\Procurement;

use App\Models\Branch;
use App\Models\Company;
use App\Models\ControlledDrugRegister;
use App\Models\Drug;
use App\Models\GoodsReceivedNote;
use App\Models\GrnItem;
use App\Models\PharmacyBatch;
use App\Models\PharmacyStockMovement;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\StockAdjustmentReason;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierCreditApplication;
use App\Models\SupplierInvoice;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnItem;
use App\Models\User;
use App\Services\ProcurementService;
use App\Services\SupplierReturnService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** B10.11 — returns to supplier: batch-pinned outward legs on an RTS
 *  document (expired/quarantined batches returnable BY DESIGN),
 *  Z-4 dispatch (creator ≠ dispatcher, B10.11S override), GRN-anchor
 *  caps at received − returned, the credit claim settles via
 *  application legs / refund stamp / Z-4 write-off — and the I-7
 *  three-way match is never rewritten. */
class SupplierReturnsTest extends TestCase
{
    use RefreshDatabase;

    protected SupplierReturnService $svc;
    protected ProcurementService $proc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = app(SupplierReturnService::class);
        $this->proc = app(ProcurementService::class);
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

    /** A store the actor is assigned to (I-9 strict). */
    protected function store(User $user, string $code = 'SRC'): Store
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $store = Store::factory()->create(['store_type' => 'pharmacy', 'active' => true]);
        $store->forceFill(['company_id' => $user->company_id, 'code' => $code])->save();
        $store->assignedUsers()->syncWithoutDetaching([$user->id]);

        return $store;
    }

    protected function supplier(User $user): Supplier
    {
        $supplier = new Supplier;
        $supplier->forceFill([
            'company_id' => $user->company_id,
            'code' => 'SUP'.fake()->unique()->numberBetween(100, 999),
            'name' => 'Acme '.fake()->unique()->numberBetween(100, 999),
            'active' => true,
        ]);
        $supplier->save();

        return $supplier;
    }

    protected function reason(User $user): StockAdjustmentReason
    {
        $r = new StockAdjustmentReason;
        $r->forceFill([
            'company_id' => $user->company_id,
            'code' => 'DMG'.fake()->unique()->numberBetween(100, 999),
            'name' => 'Damaged '.fake()->unique()->numberBetween(100, 999), 'active' => true,
        ]);
        $r->save();

        return $r;
    }

    /** A posted GRN line: PO approved → goods received into a batch.
     *  Returns [grnItem, drug, batch, supplier]. */
    protected function receipt(User $user, Store $store, float $qty = 10, float $cost = 5.0): array
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $supplier = $this->supplier($user);
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        $approver = $this->colleague($user);

        $po = $this->proc->createOrder($store, $supplier,
            [['drug_id' => $drug->id, 'quantity' => $qty, 'unit_price' => $cost]], null, null, null, $user);
        $this->proc->submitOrder($po, $user);
        $this->proc->approveOrder($po, $approver);
        $po = $po->fresh();
        $item = $po->items()->first();
        $grn = $this->proc->postGrn($po, [[
            'po_item_id' => $item->id, 'qty_received' => $qty, 'batch_no' => 'B-IN', 'unit_cost' => $cost,
        ]], null, $user);

        $grnItem = $grn->items()->first();
        $batch = PharmacyBatch::where('store_id', $store->id)->where('drug_id', $drug->id)->firstOrFail();

        return [$grnItem, $drug, $batch, $supplier];
    }

    /** A dispatched return of $qty units of the receipt's batch. */
    protected function dispatchedReturn(User $user, User $dispatcher, array $receipt, float $qty = 2): SupplierReturn
    {
        [$grnItem, , , $supplier] = $receipt;
        $reason = $this->reason($user);
        $store = Store::findOrFail($grnItem->note->store_id);
        $ret = $this->svc->createReturn($store, $supplier, [[
            'grn_item_id' => $grnItem->id, 'quantity' => $qty,
            'adjustment_reason_id' => $reason->id,
        ]], null, $user);

        return $this->svc->dispatchReturn($ret, $dispatcher);
    }

    // ---------------- draft ----------------

    /** Draft mints RTS-, anchored lines inherit drug/batch/cost. */
    public function test_draft_resolves_grn_anchor(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        [$gi, $drug, $batch, $supplier] = $this->receipt($user, $store);
        $reason = $this->reason($user);

        $ret = $this->svc->createReturn($store, $supplier, [[
            'grn_item_id' => $gi->id, 'quantity' => 3,
            'adjustment_reason_id' => $reason->id,
        ]], 'recall', $user);

        $this->assertStringStartsWith('RTS-', $ret->rts_number);
        $this->assertSame('draft', $ret->status);
        $item = $ret->items()->first();
        $this->assertSame($drug->id, $item->drug_id);
        $this->assertSame($batch->id, $item->pharmacy_batch_id);
        $this->assertSame(5.0, (float) $item->unit_cost);
        $this->assertSame(15.0, (float) $item->line_value);
    }

    /** Over the returnable remainder is refused; a second return nets
     *  what an earlier live return already took. */
    public function test_grn_cap_counts_prior_returns(): void
    {
        $user = $this->makeUser();
        $other = $this->colleague($user);
        $store = $this->store($user);
        $store->assignedUsers()->syncWithoutDetaching([$other->id]);
        $receipt = $this->receipt($user, $store, 10);
        [$gi, , , $supplier] = $receipt;
        $reason = $this->reason($user);

        $this->dispatchedReturn($user, $other, $receipt, 4);

        try {
            $this->svc->createReturn($store, $supplier, [[
                'grn_item_id' => $gi->id, 'quantity' => 7, // 10 received − 4 returned = 6
                'adjustment_reason_id' => $reason->id,
            ]], null, $user);
            $this->fail('over-return must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines', $e->errors());
        }

        // Exactly the remainder is fine.
        $ret = $this->svc->createReturn($store, $supplier, [[
            'grn_item_id' => $gi->id, 'quantity' => 6,
            'adjustment_reason_id' => $reason->id,
        ]], null, $user);
        $this->assertSame('draft', $ret->status);
    }

    /** Lines need a valid active reason (I-5). */
    public function test_reason_mandatory(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        [$gi] = $this->receipt($user, $store);
        $supplier = $this->supplier($user);

        try {
            $this->svc->createReturn($store, $supplier, [[
                'grn_item_id' => $gi->id, 'quantity' => 1,
            ]], null, $user);
            $this->fail('reason-less line must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines', $e->errors());
        }
    }

    /** Ad-hoc lines pin an explicit store batch at batch cost. */
    public function test_adhoc_line_uses_batch(): void
    {
        $user = $this->makeUser();
        $store = $this->store($user);
        [, $drug, $batch] = $this->receipt($user, $store);
        $supplier = $this->supplier($user);
        $reason = $this->reason($user);

        $ret = $this->svc->createReturn($store, $supplier, [[
            'drug_id' => $drug->id, 'pharmacy_batch_id' => $batch->id,
            'quantity' => 2, 'adjustment_reason_id' => $reason->id,
        ]], null, $user);

        $item = $ret->items()->first();
        $this->assertNull($item->grn_item_id);
        $this->assertSame($batch->id, $item->pharmacy_batch_id);
    }

    // ---------------- dispatch ----------------

    /** Z-4 — the creator never dispatches their own return; the
     *  denied attempt audits; a second user releases the goods and
     *  the batch-pinned leg posts. */
    public function test_dispatch_is_second_user_and_posts_legs(): void
    {
        $user = $this->makeUser();
        $other = $this->colleague($user);
        $store = $this->store($user);
        $store->assignedUsers()->syncWithoutDetaching([$other->id]);
        [$gi, $drug, $batch, $supplier] = $this->receipt($user, $store, 10);
        $reason = $this->reason($user);

        $ret = $this->svc->createReturn($store, $supplier, [[
            'grn_item_id' => $gi->id, 'quantity' => 3,
            'adjustment_reason_id' => $reason->id,
        ]], null, $user);

        try {
            $this->svc->dispatchReturn($ret, $user);
            $this->fail('creator dispatched own return');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('approval', $e->errors());
        }

        $ret = $this->svc->dispatchReturn($ret, $other);
        $this->assertSame('dispatched', $ret->status);
        $this->assertSame($other->id, $ret->dispatched_by);
        $this->assertSame(15.0, (float) $ret->credit_total); // 3 × 5.00

        $leg = PharmacyStockMovement::where('type', 'supplier_return')->sole();
        $this->assertSame($batch->id, $leg->pharmacy_batch_id);
        $this->assertEquals(-3.0, (float) $leg->quantity);
        $this->assertSame('supplier_return_item', $leg->source_type);
        $this->assertSame($ret->items()->first()->id, $leg->source_id);
        $this->assertSame($reason->id, $leg->adjustment_reason_id);
        $this->assertSame($leg->id, $ret->items()->first()->pharmacy_stock_movement_id);

        // Batch balance dropped.
        $this->assertEquals(7.0, (float) PharmacyStockMovement::where('pharmacy_batch_id', $batch->id)->sum('quantity'));

        // Double dispatch refuses.
        try {
            $this->svc->dispatchReturn($ret->fresh(), $other);
            $this->fail('re-dispatch must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('return', $e->errors());
        }
    }

    /** B10.11S holders may dispatch their own draft — still audited. */
    public function test_self_dispatch_override(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B10.11S' => ['approve']]);
        $store = $this->store($user);
        [$gi, , , $supplier] = $this->receipt($user, $store);
        $reason = $this->reason($user);

        $ret = $this->svc->createReturn($store, $supplier, [[
            'grn_item_id' => $gi->id, 'quantity' => 1,
            'adjustment_reason_id' => $reason->id,
        ]], null, $user);
        $ret = $this->svc->dispatchReturn($ret, $user);
        $this->assertSame('dispatched', $ret->status);
    }

    /** Expired stock is the PRIMARY return reason — the issuable
     *  exception lets the leg post where issue/dispense would refuse. */
    public function test_expired_batch_is_returnable(): void
    {
        $user = $this->makeUser();
        $other = $this->colleague($user);
        $store = $this->store($user);
        $store->assignedUsers()->syncWithoutDetaching([$other->id]);
        [$gi, , $batch, $supplier] = $this->receipt($user, $store);
        $reason = $this->reason($user);
        $batch->forceFill(['expires_at' => now()->subWeek()->toDateString()])->save();
        $this->assertFalse($batch->fresh()->isIssuable());

        $ret = $this->svc->createReturn($store, $supplier, [[
            'grn_item_id' => $gi->id, 'quantity' => 5,
            'adjustment_reason_id' => $reason->id,
        ]], null, $user);
        $ret = $this->svc->dispatchReturn($ret, $other);

        $this->assertSame('dispatched', $ret->status);
        $this->assertEquals(-5.0, (float) PharmacyStockMovement::where('type', 'supplier_return')->sole()->quantity);
    }

    /** Controlled drugs register the return leg via postLocked (I-10). */
    public function test_controlled_drug_registers(): void
    {
        $user = $this->makeUser();
        $other = $this->colleague($user);
        $store = $this->store($user);
        $store->assignedUsers()->syncWithoutDetaching([$other->id]);
        [$gi, $drug, , $supplier] = $this->receipt($user, $store);
        $drug->forceFill(['controlled' => true])->save();
        $reason = $this->reason($user);

        $ret = $this->svc->createReturn($store, $supplier, [[
            'grn_item_id' => $gi->id, 'quantity' => 2,
            'adjustment_reason_id' => $reason->id,
        ]], null, $user);
        $this->svc->dispatchReturn($ret, $other);

        $reg = ControlledDrugRegister::where('type', 'supplier_return')->sole();
        $this->assertEquals(-2.0, (float) $reg->quantity);
        $this->assertSame($drug->id, $reg->drug_id);
    }

    /** Can't plan or dispatch more than the batch physically holds. */
    public function test_batch_balance_guards(): void
    {
        $user = $this->makeUser();
        $other = $this->colleague($user);
        $store = $this->store($user);
        $store->assignedUsers()->syncWithoutDetaching([$other->id]);
        [$gi, , $batch, $supplier] = $this->receipt($user, $store, 10);
        $reason = $this->reason($user);

        $ret = $this->svc->createReturn($store, $supplier, [[
            'grn_item_id' => $gi->id, 'quantity' => 10,
            'adjustment_reason_id' => $reason->id,
        ]], null, $user);

        // Stock walked away between draft and dispatch → I-3 holds.
        PharmacyStockMovement::create([
            'store_id' => $store->id, 'drug_id' => $gi->drug_id,
            'pharmacy_batch_id' => $batch->id, 'type' => 'issue', 'quantity' => -6,
        ]);
        try {
            $this->svc->dispatchReturn($ret, $other);
            $this->fail('dispatch must refuse when the batch ran dry');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('quantity', $e->errors());
        }
    }

    /** Draft cancels with a reason; dispatched is permanent (F-1). */
    public function test_cancel_draft_only(): void
    {
        $user = $this->makeUser();
        $other = $this->colleague($user);
        $store = $this->store($user);
        $store->assignedUsers()->syncWithoutDetaching([$other->id]);
        $receipt = $this->receipt($user, $store);

        $ret = $this->svc->createReturn($store, $receipt[3], [[
            'grn_item_id' => $receipt[0]->id, 'quantity' => 1,
            'adjustment_reason_id' => $this->reason($user)->id,
        ]], null, $user);

        try {
            $this->svc->cancelReturn($ret, '   ', $user);
            $this->fail('blank reason must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason', $e->errors());
        }

        $ret = $this->svc->cancelReturn($ret, 'Supplier rejected the claim', $user);
        $this->assertSame('cancelled', $ret->status);

        $ret2 = $this->dispatchedReturn($user, $other, $receipt, 1);
        try {
            $this->svc->cancelReturn($ret2->fresh(), 'too late', $user);
            $this->fail('dispatched must not cancel');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('return', $e->errors());
        }
    }

    // ---------------- credit settlement ----------------

    /** A matched invoice for the receipt's supplier — the credit's
     *  settlement target. */
    protected function matchedInvoice(User $user, array $receipt, float $total = 50.0): SupplierInvoice
    {
        [$gi, $drug, , $supplier] = $receipt;
        $poItem = $gi->orderItem;

        return $this->proc->enterInvoice($supplier, 'SUP-'.fake()->unique()->numberBetween(100, 999),
            '2027-02-01', $gi->note->order, [[
                'purchase_order_item_id' => $poItem->id, 'drug_id' => $drug->id,
                'quantity' => (float) $gi->qty_received, 'unit_price' => (float) $gi->unit_cost,
            ]], $user)->fresh();
    }

    /** Credit legs reduce balanceDue; money + credit roll the invoice
     *  to paid. */
    public function test_credit_application_settles(): void
    {
        $user = $this->makeUser();
        $other = $this->colleague($user);
        $store = $this->store($user);
        $store->assignedUsers()->syncWithoutDetaching([$other->id]);
        $receipt = $this->receipt($user, $store, 10, 5.0); // receipt value 50
        $inv = $this->matchedInvoice($user, $receipt);
        $this->assertSame('matched', $inv->status);

        $ret = $this->dispatchedReturn($user, $other, $receipt, 4); // credit 20
        $this->assertSame(20.0, (float) $ret->credit_total);

        // Pay most of it, credit covers the rest → paid.
        $this->proc->payInvoice($inv, 30.0, 'cash', null, null, $user);
        $leg = $this->svc->applyCredit($ret->fresh(), $inv->fresh(), 20.0, $user);
        $this->assertSame(20.0, (float) $leg->amount);
        $this->assertSame('paid', $inv->fresh()->status);
        $this->assertSame(0.0, $ret->fresh()->creditOpen());
        $this->assertSame('settled', $ret->fresh()->creditStatus());
    }

    /** Over-application and wrong-supplier invoices refuse. */
    public function test_credit_guards(): void
    {
        $user = $this->makeUser();
        $other = $this->colleague($user);
        $store = $this->store($user);
        $store->assignedUsers()->syncWithoutDetaching([$other->id]);
        $receipt = $this->receipt($user, $store, 10, 5.0);
        $inv = $this->matchedInvoice($user, $receipt);
        $ret = $this->dispatchedReturn($user, $other, $receipt, 4); // credit 20

        foreach ([21.0, 0.0, -5.0] as $bad) {
            try {
                $this->svc->applyCredit($ret->fresh(), $inv->fresh(), $bad, $user);
                $this->fail("amount {$bad} must throw");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('amount', $e->errors());
            }
        }

        // Another supplier's invoice can't eat this credit.
        $otherSupplierInv = $this->proc->enterInvoice($this->supplier($user), 'OTH-1', '2027-02-01', null,
            [['drug_id' => $receipt[1]->id, 'quantity' => 1, 'unit_price' => 10]], $user);
        try {
            $this->svc->applyCredit($ret->fresh(), $otherSupplierInv, 5.0, $user);
            $this->fail('foreign supplier invoice must refuse the credit');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('invoice', $e->errors());
        }
    }

    /** Draft returns carry no credit; refund/write-off close the
     *  remainder, write-off being Z-4 vs the dispatcher. */
    public function test_refund_and_writeoff(): void
    {
        $user = $this->makeUser();
        $other = $this->colleague($user);
        $third = $this->colleague($user);
        $store = $this->store($user);
        $store->assignedUsers()->syncWithoutDetaching([$other->id, $third->id]);
        $receipt = $this->receipt($user, $store, 10, 5.0);

        // Draft → no credit.
        $draft = $this->svc->createReturn($store, $receipt[3], [[
            'grn_item_id' => $receipt[0]->id, 'quantity' => 1,
            'adjustment_reason_id' => $this->reason($user)->id,
        ]], null, $user);
        try {
            $this->svc->recordRefund($draft, 'CN-1', $user);
            $this->fail('draft credit must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('return', $e->errors());
        }

        // Refund closes the whole open remainder.
        $r1 = $this->dispatchedReturn($user, $other, $receipt, 2);
        $r1 = $this->svc->recordRefund($r1, 'credit note CN-77', $user);
        $this->assertSame(10.0, (float) $r1->refund_amount);
        $this->assertSame('settled', $r1->creditStatus());

        // Write-off: the dispatcher can't kill their own claim.
        $r2 = $this->dispatchedReturn($user, $other, $receipt, 2);
        try {
            $this->svc->writeOffCredit($r2, 'disputed', $other);
            $this->fail('dispatcher wrote off own credit');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('approval', $e->errors());
        }
        $r2 = $this->svc->writeOffCredit($r2->fresh(), 'supplier disputed the damage', $third);
        $this->assertSame(10.0, (float) $r2->writeoff_amount);
        $this->assertSame('settled', $r2->creditStatus());
    }

    /** The returnable feed shows received − already returned. */
    public function test_returnable_feed_nets_returns(): void
    {
        $user = $this->makeUser();
        $other = $this->colleague($user);
        $store = $this->store($user);
        $store->assignedUsers()->syncWithoutDetaching([$other->id]);
        $receipt = $this->receipt($user, $store, 10);
        [$gi, , , $supplier] = $receipt;

        $feed = $this->svc->returnableItems($store, $supplier);
        $this->assertCount(1, $feed);
        $this->assertSame(10.0, $feed[0]['qty_returnable']);
        $this->assertSame($gi->id, $feed[0]['grn_item_id']);

        $this->dispatchedReturn($user, $other, $receipt, 4);
        $feed = $this->svc->returnableItems($store, $supplier);
        $this->assertSame(6.0, $feed[0]['qty_returnable']);
    }

    // ---------------- HTTP ----------------

    /** Worklist is I-9-scoped; show 404s an uninvolved user; page keys
     *  gate the surface. */
    public function test_http_scoping_and_caps(): void
    {
        $user = $this->makeUser();
        $other = $this->colleague($user);
        $store = $this->store($user);
        $store->assignedUsers()->syncWithoutDetaching([$other->id]);
        $receipt = $this->receipt($user, $store);
        $ret = $this->dispatchedReturn($user, $other, $receipt, 2);

        $this->grant($user, ['B10.11' => ['view', 'create', 'edit', 'approve', 'void']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $this->actingAs($user)->get('/supplier-returns')
            ->assertOk()->assertSee($ret->rts_number);
        $this->actingAs($user)->get("/supplier-returns/{$ret->id}")->assertOk();
        $this->actingAs($user)->get("/supplier-returns/{$ret->id}/print")->assertOk();

        // A member of no involved store 404s the document.
        $stranger = $this->colleague($user);
        $this->grant($stranger, ['B10.11' => ['view', 'create', 'edit', 'approve', 'void']]);
        $this->actingAs($stranger)->get("/supplier-returns/{$ret->id}")->assertNotFound();

        // No capability → 403s, denied before the page renders.
        $noperms = $this->colleague($user);
        $this->actingAs($noperms)->get('/supplier-returns')->assertForbidden();
        $this->actingAs($noperms)->post("/supplier-returns/{$ret->id}/dispatch")->assertForbidden();
    }
}
