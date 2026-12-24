<?php

namespace App\Services;

use App\Mail\PurchaseOrderMail;
use App\Models\GoodsReceivedNote;
use App\Models\GrnItem;
use App\Models\NumberSequence;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseRequisition;
use App\Models\PurchaseRequisitionItem;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceItem;
use App\Models\SupplierPayment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/** B10.1–B10.4 — the procurement rules engine (K-4): controllers, jobs
 *  and API callers share every rule here. Conventions carried over
 *  from the pharmacy layer:
 *   - document lock → store lock ordering (V-9);
 *   - Z-4/Z-5 checks run BEFORE the transaction so the denied audit
 *     survives the rollback (witness/reversal pattern);
 *   - totals are derived, never typed (F-10);
 *   - documents are status-machines, never deleted (D-7/F-1);
 *   - GRN posting delegates to PharmacyStockService::receive — the
 *     ledger, FEFO batches and the I-10 register inherit for free. */
class ProcurementService
{
    public function __construct(protected PharmacyStockService $stock) {}

    /** The store the actor may procure for (I-9 strict): explicit id
     *  must be in their assigned set ∩ branch ∩ active; no id picks
     *  the first assigned store. Denied attempts audit + throw. */
    public function storeFor(User $actor, ?int $storeId = null): Store
    {
        $q = Store::forBranch($actor->branch_id)->where('active', true)
            ->whereHas('assignedUsers', fn ($s) => $s->where('users.id', $actor->id))
            ->orderBy('display_order')->orderBy('id');
        $store = $storeId ? (clone $q)->where('stores.id', $storeId)->first() : $q->first();

        if (! $store) {
            AuditLogger::record('denied', module: 'procurement', pageKey: 'B10.1',
                new: ['capability' => 'store', 'store_id' => $storeId],
                reason: 'Store not in the user\'s assigned set (I-9)', user: $actor);
            throw ValidationException::withMessages([
                'store' => 'You are not assigned to that store (I-9) — ask an administrator to grant access.',
            ]);
        }

        return $store;
    }

    // ==================== B10.1 — requisitions ====================

    /** Create a draft requisition (PRQ-…). Lines: [{drug_id, quantity, note?}].
     *  The supplier is the intended vendor — mandatory on the manual
     *  form; system drafts (reorder alerts) pass null and the buyer
     *  picks at PO time. A supplier-tagged requisition locks the PO
     *  to that supplier (see createOrder). */
    public function createRequisition(Store $store, ?Supplier $supplier, array $lines, ?string $neededBy, ?string $note, User $actor): PurchaseRequisition
    {
        $this->assertRequisitionLines($lines);

        return DB::transaction(function () use ($store, $supplier, $lines, $neededBy, $note, $actor) {
            $req = PurchaseRequisition::create([
                'store_id' => $store->id,
                'supplier_id' => $supplier?->id,
                'requisition_number' => NumberSequence::next($store->company_id, 'PRQ'),
                'needed_by' => $neededBy,
                'status' => 'draft',
                'requested_by' => $actor->id,
                'created_by' => $actor->id, // explicit — Z-4 keys off this; Auth::id() may be null for service callers
                'note' => $note,
            ]);

            foreach ($lines as $l) {
                PurchaseRequisitionItem::create([
                    'purchase_requisition_id' => $req->id,
                    'drug_id' => $l['drug_id'],
                    'quantity' => (float) $l['quantity'],
                    'note' => $l['note'] ?? null,
                ]);
            }

            AuditLogger::record('create', $req, new: [
                'number' => $req->requisition_number, 'store' => $store->code,
                'supplier' => $supplier?->name,
                'items' => count($lines),
            ], module: 'procurement', pageKey: 'B10.1', reason: 'Requisition raised');

            return $req;
        });
    }

    /** draft → submitted — the requester's own handoff, no approval gate. */
    public function submitRequisition(PurchaseRequisition $req, User $actor): PurchaseRequisition
    {
        $req->refresh(); // callers may pass a stale copy from a prior transition
        if ($req->status !== 'draft') {
            throw ValidationException::withMessages(['requisition' => "Requisition is {$req->status} — only drafts submit."]);
        }

        return $this->transition($req, 'submitted', 'draft', null, $actor, 'B10.1', 'Requisition submitted for approval');
    }

    /** submitted → approved. Z-4: approver ≠ requester — pre-checked
     *  OUTSIDE the transaction so the denied audit survives; the
     *  B10.1S override permission lets the requester self-approve. */
    public function approveRequisition(PurchaseRequisition $req, User $actor): PurchaseRequisition
    {
        $req->refresh();
        $self = $this->denyIfSelfApproval($req->requested_by, $actor, $req, 'B10.1',
            'You raised this requisition — a different user must approve it (Z-4).', 'B10.1S');
        if ($req->status !== 'submitted') {
            throw ValidationException::withMessages(['requisition' => "Requisition is {$req->status} — only submitted requisitions approve."]);
        }

        return DB::transaction(function () use ($req, $actor, $self) {
            $req = PurchaseRequisition::whereKey($req->id)->lockForUpdate()->firstOrFail();
            if ($req->status !== 'submitted') {
                throw ValidationException::withMessages(['requisition' => "Requisition is {$req->status} — only submitted requisitions approve."]);
            }
            $req->forceFill(['status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now()])->save();

            AuditLogger::record('approve', $req, old: ['status' => 'submitted'], new: [
                'status' => 'approved', 'approved_by' => $actor->name,
            ], module: 'procurement', pageKey: 'B10.1',
                reason: 'Requisition approved'.($self ? ' (self — B10.1S override)' : ' (Z-4)'));

            return $req;
        });
    }

    /** submitted → rejected. Z-4 + mandatory reason (U-2). */
    public function rejectRequisition(PurchaseRequisition $req, string $reason, User $actor): PurchaseRequisition
    {
        $req->refresh();
        $this->denyIfSelfApproval($req->requested_by, $actor, $req, 'B10.1',
            'You raised this requisition — a different user must reject it (Z-4).', 'B10.1S');
        if ($req->status !== 'submitted') {
            throw ValidationException::withMessages(['requisition' => "Requisition is {$req->status} — only submitted requisitions can be rejected."]);
        }

        return DB::transaction(function () use ($req, $reason, $actor) {
            $req = PurchaseRequisition::whereKey($req->id)->lockForUpdate()->firstOrFail();
            if ($req->status !== 'submitted') {
                throw ValidationException::withMessages(['requisition' => "Requisition is {$req->status} — only submitted requisitions can be rejected."]);
            }
            $req->forceFill(['status' => 'rejected', 'reject_reason' => $reason])->save();

            AuditLogger::record('update', $req, old: ['status' => 'submitted'], new: [
                'status' => 'rejected', 'reject_reason' => $reason,
            ], module: 'procurement', pageKey: 'B10.1', reason: $reason, user: $actor);

            return $req;
        });
    }

    /** Edit an UNAPPROVED requisition (draft|submitted) — supplier/
     *  needed-by/note and the line set. Approval is the point of no
     *  return; the number and store stay immutable and the prior
     *  lines soft-delete so the change stays auditable (D-7). */
    public function updateRequisition(PurchaseRequisition $req, ?Supplier $supplier, array $lines,
        ?string $neededBy, ?string $note, User $actor): PurchaseRequisition
    {
        $this->assertRequisitionLines($lines);
        $req->refresh();
        if (! in_array($req->status, ['draft', 'submitted'], true)) {
            throw ValidationException::withMessages(['requisition' => "Requisition is {$req->status} — only unapproved requisitions can be edited."]);
        }

        return DB::transaction(function () use ($req, $supplier, $lines, $neededBy, $note, $actor) {
            $req = PurchaseRequisition::whereKey($req->id)->lockForUpdate()->firstOrFail();
            if (! in_array($req->status, ['draft', 'submitted'], true)) {
                throw ValidationException::withMessages(['requisition' => "Requisition is {$req->status} — only unapproved requisitions can be edited."]);
            }

            $old = [
                'supplier' => $req->supplier?->name, 'needed_by' => $req->needed_by?->toDateString(),
                'note' => $req->note, 'items' => $req->items()->count(),
            ];

            $req->items()->delete(); // soft-delete — the prior set stays auditable
            foreach ($lines as $l) {
                PurchaseRequisitionItem::create([
                    'purchase_requisition_id' => $req->id,
                    'drug_id' => $l['drug_id'],
                    'quantity' => (float) $l['quantity'],
                    'note' => $l['note'] ?? null,
                ]);
            }

            $req->forceFill([
                'supplier_id' => $supplier?->id,
                'needed_by' => $neededBy,
                'note' => $note,
            ])->save();

            AuditLogger::record('update', $req, old: $old, new: [
                'supplier' => $supplier?->name, 'needed_by' => $neededBy,
                'note' => $note, 'items' => count($lines),
            ], module: 'procurement', pageKey: 'B10.1', reason: 'Requisition edited', user: $actor);

            return $req;
        });
    }

    /** draft|submitted → cancelled — the ask is withdrawn (mandatory
     *  reason, U-2). Approved/converted docs are already commitments —
     *  the PO cancel path handles those. */
    public function cancelRequisition(PurchaseRequisition $req, string $reason, User $actor): PurchaseRequisition
    {
        $req->refresh();
        if (! in_array($req->status, ['draft', 'submitted'], true)) {
            throw ValidationException::withMessages(['requisition' => "Requisition is {$req->status} and can't be cancelled."]);
        }

        return DB::transaction(function () use ($req, $reason, $actor) {
            $req = PurchaseRequisition::whereKey($req->id)->lockForUpdate()->firstOrFail();
            if (! in_array($req->status, ['draft', 'submitted'], true)) {
                throw ValidationException::withMessages(['requisition' => "Requisition is {$req->status} and can't be cancelled."]);
            }
            $old = $req->status;
            $req->forceFill([
                'status' => 'cancelled', 'cancelled_by' => $actor->id,
                'cancelled_at' => now(), 'cancel_reason' => $reason,
            ])->save();

            AuditLogger::record('void', $req, old: ['status' => $old], new: [
                'status' => 'cancelled', 'cancel_reason' => $reason,
            ], module: 'procurement', pageKey: 'B10.1', reason: $reason, user: $actor);

            return $req;
        });
    }

    // ==================== B10.2 — purchase orders ====================

    /** Create a draft PO (PO-…), optionally converting an approved
     *  requisition. Lines: [{drug_id, quantity, unit_price}] — total is
     *  derived here and never taken from the caller (F-10). */
    public function createOrder(Store $store, Supplier $supplier, array $lines, ?PurchaseRequisition $req,
        ?string $expectedOn, ?string $note, User $actor): PurchaseOrder
    {
        // A negative qty×price would derive a negative total and slip
        // UNDER the Z-5 approval-limit check — reject, not clamp.
        $this->assertPricedLines($lines);
        $req?->refresh();
        if ($req && $req->status !== 'approved') {
            throw ValidationException::withMessages(['requisition' => 'Only an approved requisition converts into a PO.']);
        }
        if ($req && $req->store_id !== $store->id) {
            throw ValidationException::withMessages(['requisition' => 'The requisition belongs to a different store.']);
        }
        if ($req?->supplier_id && $req->supplier_id !== $supplier->id) {
            throw ValidationException::withMessages(['supplier' => "The requisition names {$req->supplier?->name} — the order must go to that supplier."]);
        }

        return DB::transaction(function () use ($store, $supplier, $lines, $req, $expectedOn, $note, $actor) {
            $po = PurchaseOrder::create([
                'store_id' => $store->id,
                'po_number' => NumberSequence::next($store->company_id, 'PO'),
                'supplier_id' => $supplier->id,
                'purchase_requisition_id' => $req?->id,
                'expected_on' => $expectedOn,
                'status' => 'draft',
                'total' => 0,
                'note' => $note,
                'created_by' => $actor->id, // explicit — Z-4/Z-5 key off this; Auth::id() may be null for service callers
            ]);

            $total = 0.0;
            foreach ($lines as $l) {
                $lineTotal = round((float) $l['quantity'] * (float) $l['unit_price'], 2);
                PurchaseOrderItem::create([
                    'purchase_order_id' => $po->id,
                    'drug_id' => $l['drug_id'],
                    'quantity' => (float) $l['quantity'],
                    'unit_price' => (float) $l['unit_price'],
                    'line_total' => $lineTotal,
                    'received_qty' => 0,
                ]);
                $total += $lineTotal;
            }
            $po->forceFill(['total' => $total])->save();

            // The requisition's need is now committed to a document.
            if ($req) {
                $req->forceFill(['status' => 'converted'])->save();
            }

            AuditLogger::record('create', $po, new: [
                'number' => $po->po_number, 'supplier' => $supplier->name,
                'items' => count($lines), 'total' => $total,
                'requisition' => $req?->requisition_number,
            ], module: 'procurement', pageKey: 'B10.2', reason: 'Purchase order raised');

            return $po;
        });
    }

    /** draft → pending_approval — the buyer's own handoff. */
    public function submitOrder(PurchaseOrder $po, User $actor): PurchaseOrder
    {
        $po->refresh();
        if ($po->status !== 'draft') {
            throw ValidationException::withMessages(['order' => "Order is {$po->status} — only drafts submit."]);
        }

        return $this->transition($po, 'pending_approval', 'draft', null, $actor, 'B10.2', 'PO submitted for approval');
    }

    /** pending_approval → approved. Z-4 approver ≠ creator; Z-5 the
     *  approver's B10.2 limit_value must cover the PO total. Both
     *  checks pre-transaction so the denied audit survives. */
    public function approveOrder(PurchaseOrder $po, User $actor): PurchaseOrder
    {
        $po->refresh();
        $self = $this->denyIfSelfApproval($po->created_by, $actor, $po, 'B10.2',
            'You created this order — a different user must approve the spend (Z-4).', 'B10.2S');

        $limit = $actor->permissionLimit('B10.2');
        if ($limit !== null && (float) $po->total > $limit) {
            AuditLogger::record('denied', $po, new: [
                'capability' => 'approve', 'total' => (float) $po->total, 'limit' => $limit,
            ], module: 'procurement', pageKey: 'B10.2', user: $actor,
                reason: "PO total {$po->total} exceeds approver's limit {$limit} (Z-5)");
            throw ValidationException::withMessages([
                'order' => "PO total exceeds your approval limit of {$limit} — it needs a higher approver (Z-5).",
            ]);
        }

        return DB::transaction(function () use ($po, $actor, $self) {
            $po = PurchaseOrder::whereKey($po->id)->lockForUpdate()->firstOrFail();
            if ($po->status !== 'pending_approval') {
                throw ValidationException::withMessages(['order' => "Order is {$po->status} — only pending orders approve."]);
            }
            $po->forceFill(['status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now()])->save();

            AuditLogger::record('approve', $po, old: ['status' => 'pending_approval'], new: [
                'status' => 'approved', 'approved_by' => $actor->name,
            ], module: 'procurement', pageKey: 'B10.2',
                reason: 'PO approved'.($self ? ' (self — B10.2S override; Z-5 limit checked)' : ' (Z-4 + Z-5 limit)'));

            return $po;
        });
    }

    /** approved → sent — the document went to the supplier. */
    public function markSent(PurchaseOrder $po, User $actor): PurchaseOrder
    {
        $po->refresh();
        if ($po->status !== 'approved') {
            throw ValidationException::withMessages(['order' => "Order is {$po->status} — only approved orders are sent."]);
        }

        return $this->transition($po, 'sent', 'approved', null, $actor, 'B10.2', 'PO marked sent to supplier');
    }

    /** Cancel — only before any receipt; mandatory reason (U-2). Once
     *  stock has arrived the return-to-supplier path applies. */
    public function cancelOrder(PurchaseOrder $po, string $reason, User $actor): PurchaseOrder
    {
        $po->refresh();
        if ($po->items()->where('received_qty', '>', 0)->exists()) {
            throw ValidationException::withMessages(['order' => 'Stock has already been received — use returns-to-supplier (B10.11), not cancel.']);
        }
        if (! in_array($po->status, ['draft', 'pending_approval', 'approved', 'sent'], true)) {
            throw ValidationException::withMessages(['order' => "Order is {$po->status} and can't be cancelled."]);
        }

        return DB::transaction(function () use ($po, $reason, $actor) {
            $po = PurchaseOrder::whereKey($po->id)->lockForUpdate()->firstOrFail();
            $old = $po->status;
            $po->forceFill([
                'status' => 'cancelled', 'cancelled_by' => $actor->id,
                'cancelled_at' => now(), 'cancel_reason' => $reason,
            ])->save();

            AuditLogger::record('void', $po, old: ['status' => $old], new: [
                'status' => 'cancelled', 'cancel_reason' => $reason,
            ], module: 'procurement', pageKey: 'B10.2', reason: $reason, user: $actor);

            return $po;
        });
    }

    /** received → closed — bookkeeping tidy after the last GRN. */
    public function closeOrder(PurchaseOrder $po, User $actor): PurchaseOrder
    {
        $po->refresh();
        if ($po->status !== 'received') {
            throw ValidationException::withMessages(['order' => "Order is {$po->status} — only fully received orders close."]);
        }

        return $this->transition($po, 'closed', 'received', null, $actor, 'B10.2', 'PO closed');
    }

    /** Edit an UNAPPROVED PO (draft|pending_approval) — supplier/
     *  expected-date/note and the line set; the total re-derives
     *  (F-10). Approval is the point of no return. The requisition's
     *  supplier lock still holds — a converted PRQ can't be redirected
     *  to another vendor by editing. Prior lines soft-delete
     *  (auditable, D-7). */
    public function updateOrder(PurchaseOrder $po, Supplier $supplier, array $lines,
        ?string $expectedOn, ?string $note, User $actor): PurchaseOrder
    {
        $this->assertPricedLines($lines);
        $po->refresh();
        if (! in_array($po->status, ['draft', 'pending_approval'], true)) {
            throw ValidationException::withMessages(['order' => "Order is {$po->status} — only unapproved orders can be edited."]);
        }
        $locked = $po->requisition?->supplier_id;
        if ($locked && (int) $locked !== (int) $supplier->id) {
            throw ValidationException::withMessages(['supplier' => "The requisition names {$po->requisition->supplier?->name} — the order must go to that supplier."]);
        }

        return DB::transaction(function () use ($po, $supplier, $lines, $expectedOn, $note, $actor) {
            $po = PurchaseOrder::whereKey($po->id)->lockForUpdate()->firstOrFail();
            if (! in_array($po->status, ['draft', 'pending_approval'], true)) {
                throw ValidationException::withMessages(['order' => "Order is {$po->status} — only unapproved orders can be edited."]);
            }

            $old = [
                'supplier' => $po->supplier?->name, 'expected_on' => $po->expected_on?->toDateString(),
                'note' => $po->note, 'items' => $po->items()->count(), 'total' => (float) $po->total,
            ];

            $po->items()->delete(); // soft-delete — the prior set stays auditable
            $total = 0.0;
            foreach ($lines as $l) {
                $lineTotal = round((float) $l['quantity'] * (float) $l['unit_price'], 2);
                PurchaseOrderItem::create([
                    'purchase_order_id' => $po->id,
                    'drug_id' => $l['drug_id'],
                    'quantity' => (float) $l['quantity'],
                    'unit_price' => (float) $l['unit_price'],
                    'line_total' => $lineTotal,
                    'received_qty' => 0,
                ]);
                $total += $lineTotal;
            }

            $po->forceFill([
                'supplier_id' => $supplier->id,
                'expected_on' => $expectedOn,
                'note' => $note,
                'total' => $total,
            ])->save();

            AuditLogger::record('update', $po, old: $old, new: [
                'supplier' => $supplier->name, 'expected_on' => $expectedOn,
                'note' => $note, 'items' => count($lines), 'total' => $total,
            ], module: 'procurement', pageKey: 'B10.2', reason: 'Purchase order edited', user: $actor);

            return $po;
        });
    }

    // ==================== B10.3 — goods received note ====================

    /** Post a GRN against a receivable PO. Every accepted line runs
     *  PharmacyStockService::receive → batch/FEFO/ledger/I-10 register
     *  all inherit (I-1/I-2); the movement links back on the GRN item.
     *  Lines: [{po_item_id, qty_received, batch_no, expires_at?,
     *          unit_cost?, qty_rejected?, reject_reason?}]
     *  Strict: qty_received ≤ the PO line's open qty — over-deliveries
     *  need a PO amendment, not a silent over-receipt. */
    public function postGrn(PurchaseOrder $po, array $lines, ?string $note, User $actor): GoodsReceivedNote
    {
        if (empty($lines)) {
            throw ValidationException::withMessages(['lines' => 'A GRN needs at least one line.']);
        }

        // I-9 — the receiver must be assigned to the PO's store. Outside
        // the transaction so the denied audit survives the rollback.
        $store = Store::findOrFail($po->store_id);
        if (! $store->hasAssignedUser($actor)) {
            AuditLogger::record('denied', $po, new: ['capability' => 'create', 'store' => $store->code],
                module: 'procurement', pageKey: 'B10.3', user: $actor,
                reason: 'GRN receiver is not assigned to the order store (I-9)');
            throw ValidationException::withMessages([
                'store' => 'You are not assigned to this order\'s store (I-9).',
            ]);
        }

        return DB::transaction(function () use ($po, $lines, $note, $actor, $store) {
            $po = PurchaseOrder::whereKey($po->id)->lockForUpdate()->firstOrFail(); // V-9 doc lock
            if (! $po->isReceivable()) {
                throw ValidationException::withMessages(['order' => "Order is {$po->status} — only approved/sent orders receive."]);
            }

            $grn = GoodsReceivedNote::create([
                'store_id' => $store->id,
                'grn_number' => NumberSequence::next($po->company_id, 'GRN'),
                'purchase_order_id' => $po->id,
                'received_by' => $actor->id,
                'created_by' => $actor->id,
                'received_at' => now(),
                'status' => 'posted',
                'note' => $note,
            ]);

            foreach ($lines as $l) {
                $poItem = PurchaseOrderItem::where('purchase_order_id', $po->id)
                    ->lockForUpdate()->findOrFail($l['po_item_id']);
                $received = (float) ($l['qty_received'] ?? 0);
                $rejected = (float) ($l['qty_rejected'] ?? 0);

                if ($received < 0 || $rejected < 0) {
                    throw ValidationException::withMessages(['lines' => 'Quantities cannot be negative.']);
                }
                if ($received === 0.0 && $rejected === 0.0) {
                    continue; // untouched line — nothing posted
                }
                if ($received > $poItem->openQty() + 0.0005) {
                    throw ValidationException::withMessages([
                        'lines' => "Receiving {$received} but only {$poItem->openQty()} open on {$poItem->drug->name} — amend the PO for over-delivery.",
                    ]);
                }
                if ($rejected > 0 && empty($l['reject_reason'])) {
                    throw ValidationException::withMessages(['lines' => 'A reject reason is required for rejected quantities (I-5).']);
                }

                $movement = null;
                if ($received > 0) {
                    // The locked receive path: batch find-or-create + the
                    // receipt movement + controlled-register hook if the
                    // drug is flagged. Store lock taken inside receive().
                    $movement = $this->stock->receive($store, $poItem->drug, [
                        'quantity' => $received,
                        'batch_no' => $l['batch_no'] ?? null,
                        'expires_at' => $l['expires_at'] ?? null,
                        // The landed cost is the receiver's override or
                        // the agreed PO price — batch, GRN item and the
                        // catalogue reference all carry the same truth.
                        'unit_cost' => $l['unit_cost'] ?? $poItem->unit_price,
                        'supplier_id' => $po->supplier_id,
                        'source_type' => 'grn_item',
                        'source_id' => null, // backfilled below once the item exists
                        'page_key' => 'B10.3',
                    ], $actor);
                }

                $grnItem = GrnItem::create([
                    'goods_received_note_id' => $grn->id,
                    'purchase_order_item_id' => $poItem->id,
                    'drug_id' => $poItem->drug_id,
                    'batch_no' => $received > 0 ? ($l['batch_no'] ?? null) : ($l['batch_no'] ?? '—'),
                    'expires_at' => $l['expires_at'] ?? null,
                    'qty_ordered' => (float) $poItem->quantity,
                    'qty_received' => $received,
                    'qty_rejected' => $rejected,
                    'reject_reason' => $l['reject_reason'] ?? null,
                    'unit_cost' => $l['unit_cost'] ?? $poItem->unit_price,
                    'pharmacy_stock_movement_id' => $movement?->id,
                ]);

                if ($movement) {
                    $movement->forceFill(['source_id' => $grnItem->id])->save();
                }

                // Rollup → PO line → PO status.
                $poItem->forceFill(['received_qty' => (float) $poItem->received_qty + $received])->save();
            }

            $po->refresh();
            $fully = $po->items()->whereRaw('received_qty + 0.0005 < quantity')->doesntExist();
            $any = $po->items()->where('received_qty', '>', 0)->exists();
            $newStatus = $fully ? 'received' : ($any ? 'part_received' : $po->status);
            if ($po->status !== $newStatus) {
                $po->forceFill(['status' => $newStatus])->save();
            }

            AuditLogger::record('create', $grn, new: [
                'number' => $grn->grn_number, 'po' => $po->po_number,
                'lines' => count($lines), 'po_status' => $po->status,
            ], module: 'procurement', pageKey: 'B10.3', reason: 'Goods received (I-7 leg 2)');

            return $grn;
        });
    }

    // ==================== B10.4 — supplier invoice (I-7 leg 3) ====================

    /** Enter the supplier's invoice and run the three-way match:
     *  each item's qty vs the PO line's GRN-received qty, and price vs
     *  the PO line's agreed price. Items: [{purchase_order_item_id?,
     *  drug_id, quantity, unit_price}]. */
    public function enterInvoice(Supplier $supplier, string $invoiceNo, string $invoiceDate,
        ?PurchaseOrder $po, array $items, User $actor): SupplierInvoice
    {
        $this->assertPricedLines($items, 'An invoice', 'items');
        if ($po && $po->supplier_id !== $supplier->id) {
            throw ValidationException::withMessages(['supplier' => 'The invoice supplier differs from the PO supplier.']);
        }
        if ($po && (int) $po->branch_id !== (int) $actor->branch_id) {
            throw ValidationException::withMessages(['order' => 'That order belongs to another branch.']);
        }

        return DB::transaction(function () use ($supplier, $invoiceNo, $invoiceDate, $po, $items, $actor) {
            $inv = SupplierInvoice::create([
                'sinv_number' => NumberSequence::next($supplier->company_id, 'SINV'),
                'supplier_id' => $supplier->id,
                'purchase_order_id' => $po?->id,
                'invoice_no' => $invoiceNo,
                'invoice_date' => $invoiceDate,
                'total' => 0,
                'status' => 'pending_match',
                'created_by' => $actor->id, // explicit — Z-4 keys off this
            ]);

            [$total, $detail, $allMatched] = $this->matchInvoiceLines($inv, $po, $items);

            $inv->forceFill([
                'total' => $total,
                'status' => $allMatched ? 'matched' : 'variance',
                'match_detail' => $detail,
            ])->save();

            AuditLogger::record('create', $inv, new: [
                'number' => $inv->sinv_number, 'supplier_invoice_no' => $invoiceNo,
                'po' => $po?->po_number, 'total' => $total, 'match' => $inv->status,
            ], module: 'procurement', pageKey: 'B10.4', reason: 'Supplier invoice matched (I-7 leg 3)');

            return $inv;
        });
    }

    /** Write the invoice's item rows and run the I-7 match against the
     *  linked PO (null → every line 'unmatched'). Returns
     *  [total, match_detail, allMatched] — shared by enterInvoice and
     *  updateInvoice so an edited bill re-matches identically. */
    protected function matchInvoiceLines(SupplierInvoice $inv, ?PurchaseOrder $po, array $items): array
    {
        $total = 0.0;
        $detail = [];
        $allMatched = true;

        foreach ($items as $it) {
            $lineTotal = round((float) $it['quantity'] * (float) $it['unit_price'], 2);
            $verdict = 'unmatched';
            $poItem = null;
            $received = 0.0;

            if ($po && ! empty($it['purchase_order_item_id'])) {
                $poItem = $po->items()->where('id', $it['purchase_order_item_id'])->first();
            }
            if ($poItem) {
                $received = (float) GrnItem::where('purchase_order_item_id', $poItem->id)->sum('qty_received');
                $priceOk = abs((float) $it['unit_price'] - (float) $poItem->unit_price) <= 0.005;
                $qtyOk = abs((float) $it['quantity'] - $received) <= 0.0005;
                $verdict = ! $priceOk ? 'price_variance' : (! $qtyOk ? 'qty_variance' : 'matched');
            }
            if ($verdict !== 'matched') {
                $allMatched = false;
            }

            $drugId = $it['drug_id'] ?? $poItem?->drug_id;
            if (! $drugId) {
                throw ValidationException::withMessages(['items' => 'Each invoice line needs a drug or a linked PO item.']);
            }

            SupplierInvoiceItem::create([
                'supplier_invoice_id' => $inv->id,
                'purchase_order_item_id' => $poItem?->id,
                'drug_id' => $drugId,
                'quantity' => (float) $it['quantity'],
                'unit_price' => (float) $it['unit_price'],
                'line_total' => $lineTotal,
                'match_status' => $verdict,
            ]);
            $total += $lineTotal;
            $detail[] = [
                'drug_id' => $drugId,
                'po_item' => $poItem?->id,
                'po_qty' => $poItem ? (float) $poItem->quantity : null,
                'grn_qty' => $received,
                'sinv_qty' => (float) $it['quantity'],
                'po_price' => $poItem ? (float) $poItem->unit_price : null,
                'sinv_price' => (float) $it['unit_price'],
                'verdict' => $verdict,
            ];
        }

        return [$total, $detail, $allMatched];
    }

    /** variance → matched: a DIFFERENT user signs the mismatch off
     *  (Z-4) — pre-checked outside the transaction. */
    public function confirmVariance(SupplierInvoice $inv, User $actor): SupplierInvoice
    {
        $inv->refresh();
        $self = $this->denyIfSelfApproval($inv->created_by, $actor, $inv, 'B10.4',
            'You entered this invoice — a different user must confirm its variance (Z-4).', 'B10.4S');
        if ($inv->status !== 'variance') {
            throw ValidationException::withMessages(['invoice' => "Invoice is {$inv->status} — only variance invoices need confirmation."]);
        }

        return DB::transaction(function () use ($inv, $actor, $self) {
            $inv = SupplierInvoice::whereKey($inv->id)->lockForUpdate()->firstOrFail();
            if ($inv->status !== 'variance') {
                throw ValidationException::withMessages(['invoice' => "Invoice is {$inv->status} — only variance invoices need confirmation."]);
            }
            $inv->forceFill(['status' => 'matched', 'confirmed_by' => $actor->id, 'confirmed_at' => now()])->save();

            AuditLogger::record('approve', $inv, old: ['status' => 'variance'], new: [
                'status' => 'matched', 'confirmed_by' => $actor->name,
            ], module: 'procurement', pageKey: 'B10.4',
                reason: 'Variance confirmed — cleared for payment'.($self ? ' (self — B10.4S override)' : ' (Z-4)'));

            return $inv;
        });
    }

    /** Edit an UNPAID invoice — bill number/date, supplier/PO link and
     *  the line set; the I-7 match re-runs so the verdict stays honest
     *  (a changed bill earns its own variance sign-off — the prior
     *  confirmation clears). Blocked once a posted payment exists —
     *  reverse it first (F-1). */
    public function updateInvoice(SupplierInvoice $inv, Supplier $supplier, ?PurchaseOrder $po,
        string $invoiceNo, string $invoiceDate, array $items, User $actor): SupplierInvoice
    {
        $this->assertPricedLines($items, 'An invoice', 'items');
        if ($po && $po->supplier_id !== $supplier->id) {
            throw ValidationException::withMessages(['supplier' => 'The invoice supplier differs from the PO supplier.']);
        }
        if ($po && (int) $po->branch_id !== (int) $actor->branch_id) {
            throw ValidationException::withMessages(['order' => 'That order belongs to another branch.']);
        }
        $inv->refresh();
        $this->assertInvoiceUnpaid($inv, 'edited');

        return DB::transaction(function () use ($inv, $supplier, $po, $invoiceNo, $invoiceDate, $items, $actor) {
            $inv = SupplierInvoice::whereKey($inv->id)->lockForUpdate()->firstOrFail();
            $this->assertInvoiceUnpaid($inv, 'edited');

            $old = [
                'supplier' => $inv->supplier?->name, 'po' => $inv->order?->po_number,
                'invoice_no' => $inv->invoice_no, 'invoice_date' => $inv->invoice_date?->toDateString(),
                'items' => $inv->items()->count(), 'total' => (float) $inv->total,
                'status' => $inv->status,
            ];

            $inv->items()->delete(); // soft-delete — the prior bill stays auditable
            $inv->forceFill([
                'supplier_id' => $supplier->id,
                'purchase_order_id' => $po?->id,
                'invoice_no' => $invoiceNo,
                'invoice_date' => $invoiceDate,
            ])->save();

            [$total, $detail, $allMatched] = $this->matchInvoiceLines($inv, $po, $items);

            $inv->forceFill([
                'total' => $total,
                'status' => $allMatched ? 'matched' : 'variance',
                'match_detail' => $detail,
                'confirmed_by' => null, 'confirmed_at' => null, // re-earn the sign-off
            ])->save();

            AuditLogger::record('update', $inv, old: $old, new: [
                'supplier' => $supplier->name, 'po' => $po?->po_number,
                'invoice_no' => $invoiceNo, 'invoice_date' => $invoiceDate,
                'items' => count($items), 'total' => $total, 'status' => $inv->status,
            ], module: 'procurement', pageKey: 'B10.4', reason: 'Supplier invoice edited — match re-run', user: $actor);

            return $inv;
        });
    }

    /** unpaid → cancelled — a bill entered wrongly or never owed
     *  (mandatory reason, U-2). A posted payment must be reversed
     *  before the invoice can die. */
    public function cancelInvoice(SupplierInvoice $inv, string $reason, User $actor): SupplierInvoice
    {
        $inv->refresh();
        $this->assertInvoiceUnpaid($inv, 'cancelled');

        return DB::transaction(function () use ($inv, $reason, $actor) {
            $inv = SupplierInvoice::whereKey($inv->id)->lockForUpdate()->firstOrFail();
            $this->assertInvoiceUnpaid($inv, 'cancelled');

            $old = $inv->status;
            $inv->forceFill([
                'status' => 'cancelled', 'cancelled_by' => $actor->id,
                'cancelled_at' => now(), 'cancel_reason' => $reason,
            ])->save();

            AuditLogger::record('void', $inv, old: ['status' => $old], new: [
                'status' => 'cancelled', 'cancel_reason' => $reason,
            ], module: 'procurement', pageKey: 'B10.4', reason: $reason, user: $actor);

            return $inv;
        });
    }

    // ==================== B10.4 — supplier payments (cash-out leg) ====================

    /** Post a payment against a MATCHED invoice. Only invoices that
     *  cleared the three-way match can be paid — a pending_match or
     *  unconfirmed-variance bill means the goods/price aren't proven.
     *  client_ref replays the original payment (V-8). */
    public function payInvoice(SupplierInvoice $inv, float $amount, string $method,
        ?string $reference, ?string $clientRef, User $actor, ?int $bankAccountId = null): SupplierPayment
    {
        // V-8 — a retried submit returns the SAME payment, never a second row.
        if ($clientRef) {
            $existing = SupplierPayment::where('supplier_invoice_id', $inv->id)
                ->where('client_ref', $clientRef)->first();
            if ($existing) {
                return $existing;
            }
        }
        if (! in_array($method, SupplierPayment::METHODS, true)) {
            throw ValidationException::withMessages(['method' => 'Unknown payment method.']);
        }
        if (in_array($method, SupplierPayment::REFERENCE_REQUIRED, true) && empty($reference)) {
            throw ValidationException::withMessages(['reference' => 'A reference is required for this payment method.']);
        }

        return DB::transaction(function () use ($inv, $amount, $method, $reference, $clientRef, $actor, $bankAccountId) {
            $inv = SupplierInvoice::whereKey($inv->id)->lockForUpdate()->firstOrFail(); // V-9
            if ($inv->status !== 'matched') {
                throw ValidationException::withMessages([
                    'invoice' => "Invoice is {$inv->status} — only matched invoices can be paid.",
                ]);
            }
            $due = $inv->balanceDue(); // total − payments − applied return credit (B10.11)
            if ($amount <= 0) {
                throw ValidationException::withMessages(['amount' => 'Amount must be positive.']);
            }
            if ($amount > $due + 0.005) {
                throw ValidationException::withMessages([
                    'amount' => "Amount exceeds the outstanding balance of {$due}.",
                ]);
            }

            $payment = SupplierPayment::create([
                'supplier_invoice_id' => $inv->id,
                'bank_account_id' => $bankAccountId,
                'payment_number' => NumberSequence::next($inv->company_id, 'SPAY'),
                'amount' => $amount,
                'method' => $method,
                'reference' => $reference,
                'client_ref' => $clientRef,
                'paid_by' => $actor->id,
                'created_by' => $actor->id, // explicit — Z-4 keys off this
                'paid_at' => now(),
                'status' => 'posted',
            ]);

            $inv->paid_total = round($inv->payments()->where('status', 'posted')->sum('amount'), 2);
            $fullyPaid = $inv->balanceDue() <= 0.005;
            if ($fullyPaid) {
                $inv->status = 'paid';
            }
            $inv->save();

            AuditLogger::record('create', $payment, new: [
                'number' => $payment->payment_number, 'invoice' => $inv->sinv_number,
                'amount' => $amount, 'method' => $method,
                'invoice_status' => $inv->status,
            ], module: 'procurement', pageKey: 'B10.4', reason: 'Supplier payment posted');

            // B12 GL posting hook
            app(\App\Services\GlService::class)->postFor('supplier_payment.posted', $payment, [], $actor);

            return $payment;
        });
    }

    /** Reverse a posted supplier payment (F-1). Z-4: the payer can't
     *  reverse their own payment — pre-checked OUTSIDE the transaction
     *  so the denied audit survives. */
    public function reverseSupplierPayment(SupplierPayment $payment, string $reason, User $actor): SupplierPayment
    {
        $payment->refresh();
        if ((int) $payment->paid_by === (int) $actor->id) {
            AuditLogger::record('denied', $payment, new: ['capability' => 'void'],
                module: 'procurement', pageKey: 'B10.4', user: $actor,
                reason: 'Payer cannot reverse their own supplier payment (Z-4)');
            throw ValidationException::withMessages([
                'payment' => 'You posted this payment — a different user must reverse it (Z-4).',
            ]);
        }

        return DB::transaction(function () use ($payment, $reason, $actor) {
            $payment = SupplierPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($payment->status !== 'posted') {
                throw ValidationException::withMessages(['payment' => "Payment is {$payment->status} — nothing to reverse."]);
            }
            $inv = SupplierInvoice::whereKey($payment->supplier_invoice_id)->lockForUpdate()->firstOrFail();
            $oldPaidTotal = (float) $inv->paid_total;

            $payment->forceFill([
                'status' => 'reversed',
                'reversed_reason' => $reason,
                'reversed_by' => $actor->id,
                'reversed_at' => now(),
            ])->save();

            $inv->paid_total = round($inv->payments()->where('status', 'posted')->sum('amount'), 2);
            if ($inv->status === 'paid') {
                $inv->status = 'matched'; // paid again → re-settles to paid
            }
            $inv->save();

            AuditLogger::record('void', $payment, old: [
                'status' => 'posted', 'invoice_paid_total' => $oldPaidTotal,
            ], new: [
                'status' => 'reversed', 'reversed_reason' => $reason,
                'invoice_paid_total' => (float) $inv->paid_total,
            ], module: 'procurement', pageKey: 'B10.4', reason: $reason, user: $actor);

            // B12 GL posting hook
            app(\App\Services\GlService::class)->postFor('supplier_payment.reversed', $payment, ['reason' => $reason], $actor);

            return $payment;
        });
    }

    /** B10.2 — email the PO document to the supplier. Only post-approval
     *  statuses are mailable (a draft/pending PO is not an official
     *  document; cancelled/closed are dead). Stamps emailed_to/at and
     *  audits the send (U-2). */
    public function emailOrder(PurchaseOrder $po, ?string $to, ?string $note, User $actor): PurchaseOrder
    {
        $po->refresh();
        $po->loadMissing([
            'supplier:id,name,contact_person,phone,email',
            'store:id,code,name', 'company:id,name',
            'items.drug:id,name,strength,dosage_form_id',
            'items.drug.dosageForm:id,name',
        ]);

        if (! in_array($po->status, PurchaseOrder::EMAILABLE, true)) {
            throw ValidationException::withMessages([
                'status' => "Order is {$po->status} — only approved or later orders can be emailed.",
            ]);
        }

        $to = trim((string) $to) !== '' ? trim((string) $to) : $po->supplier?->email;
        if (empty($to)) {
            throw ValidationException::withMessages([
                'to' => 'The supplier has no email on file — provide a recipient.',
            ]);
        }
        if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages(['to' => 'Invalid recipient address.']);
        }

        try {
            Mail::to($to)->send(new PurchaseOrderMail($po, $note));
        } catch (\Throwable $e) {
            throw ValidationException::withMessages([
                'to' => 'The email could not be sent: '.$e->getMessage(),
            ]);
        }

        $po->forceFill(['emailed_to' => $to, 'emailed_at' => now()])->save();

        AuditLogger::record('email', $po, new: [
            'po' => $po->po_number, 'to' => $to, 'status' => $po->status,
        ], module: 'procurement', pageKey: 'B10.2', reason: 'Purchase order emailed to supplier', user: $actor);

        return $po;
    }

    // ==================== internals ====================

    /** Z-4 — the requester/creator can never approve their own
     *  document. Runs OUTSIDE any transaction; writes a denied audit
     *  that survives the throw. */
    /** Z-4 helper — the denied audit is written here, OUTSIDE any
     *  caller transaction, so it survives the rollback that follows.
     *  A role holding the {pageKey}S 'approve' capability may act on
     *  its own document (assignable self-approval override, same
     *  pattern as A8.24S/B6.6S/B7.3S). Returns whether the actor IS
     *  the creator so callers can stamp the override on the audit. */
    protected function denyIfSelfApproval(?int $creatorId, User $actor, $record, string $pageKey,
        string $message, ?string $overrideKey = null): bool
    {
        $self = (int) $creatorId === (int) $actor->id;
        if ($self && ($overrideKey === null || ! $actor->hasPermission($overrideKey, 'approve'))) {
            AuditLogger::record('denied', $record, new: ['capability' => 'approve'],
                module: 'procurement', pageKey: $pageKey, user: $actor, reason: $message);
            throw ValidationException::withMessages(['approval' => $message]);
        }

        return $self;
    }

    /** Shared line-shape checks for requisition lines (no price) —
     *  keeps the create/update paths identical. */
    protected function assertRequisitionLines(array $lines): void
    {
        if (empty($lines)) {
            throw ValidationException::withMessages(['lines' => 'A requisition needs at least one line.']);
        }
        foreach ($lines as $l) {
            if ((float) ($l['quantity'] ?? 0) <= 0) {
                throw ValidationException::withMessages(['lines' => 'Every line needs a positive quantity.']);
            }
        }
    }

    /** Shared line-shape checks for priced lines (orders/invoices) —
     *  negative prices rejected so a derived total can't slip under
     *  the Z-5 limit check. */
    protected function assertPricedLines(array $lines, string $label = 'A purchase order', string $key = 'lines'): void
    {
        if (empty($lines)) {
            throw ValidationException::withMessages([$key => "{$label} needs at least one line."]);
        }
        foreach ($lines as $l) {
            if ((float) ($l['quantity'] ?? 0) <= 0) {
                throw ValidationException::withMessages([$key => 'Every line needs a positive quantity.']);
            }
            if ((float) ($l['unit_price'] ?? -1) < 0) {
                throw ValidationException::withMessages([$key => 'Unit prices cannot be negative.']);
            }
        }
    }

    /** An invoice is open to edit/cancel only while it could still be
     *  matched — pending_match/variance/matched — and no posted
     *  payment anchors it (F-1: money out the door reverses, not edits). */
    protected function assertInvoiceUnpaid(SupplierInvoice $inv, string $verb): void
    {
        if (! in_array($inv->status, ['pending_match', 'matched', 'variance'], true)
            || $inv->payments()->where('status', 'posted')->exists()) {
            throw ValidationException::withMessages([
                'invoice' => "Invoice is {$inv->status} — only unpaid invoices can be {$verb}.",
            ]);
        }
    }

    /** Small audited status transition used by submit/send/close. */
    protected function transition($model, string $to, string $from, ?string $reason, User $actor, string $pageKey, string $auditReason)
    {
        return DB::transaction(function () use ($model, $to, $from, $reason, $actor, $pageKey, $auditReason) {
            // V-9 — re-fetch under a row lock; a fresh() + lockForUpdate()
            // on a hydrated model would NOT actually lock anything.
            $model = $model::whereKey($model->id)->lockForUpdate()->firstOrFail();
            if ($model->status !== $from) {
                throw ValidationException::withMessages([
                    'status' => "Document is {$model->status} — this action needs {$from}.",
                ]);
            }
            $model->forceFill(['status' => $to])->save();

            AuditLogger::record('update', $model, old: ['status' => $from], new: ['status' => $to],
                module: 'procurement', pageKey: $pageKey, reason: $reason ?? $auditReason, user: $actor);

            return $model;
        });
    }
}
