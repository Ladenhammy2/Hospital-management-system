<?php

namespace App\Services;

use App\Models\Drug;
use App\Models\GrnItem;
use App\Models\NumberSequence;
use App\Models\PharmacyBatch;
use App\Models\PharmacyStockMovement;
use App\Models\StockAdjustmentReason;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierCreditApplication;
use App\Models\SupplierInvoice;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B10.11 — returns to supplier: the post-receipt exit back to the
 *  vendor. Conventions carried over from transfers/indents:
 *   - Z-4/Z-5-style checks run BEFORE the transaction so the denied
 *     audit survives the rollback (dispatch: creator ≠ dispatcher,
 *     B10.11S overrides);
 *   - outward legs post through postLocked pinned to the batch —
 *     ledger, I-10 register and provenance all inherit;
 *   - expired/quarantined batches are RETURNABLE by design (they're
 *     the primary return reasons) — the type joins the postLocked
 *     issuable exception;
 *   - the credit is a claim on the supplier: applied legs reduce his
 *     invoices' balance due, refund/write-off stamps close the rest;
 *   - the three-way match is deliberately untouched — a return never
 *     rewrites receipt history; the money settles after. */
class SupplierReturnService
{
    public function __construct(protected PharmacyStockService $stock) {}

    /** The store the actor may return from (I-9 strict) — same
     *  contract as ProcurementService::storeFor under the B10.11 key. */
    public function storeFor(User $actor, ?int $storeId = null): Store
    {
        $q = Store::forBranch($actor->branch_id)->where('active', true)
            ->whereHas('assignedUsers', fn ($s) => $s->where('users.id', $actor->id))
            ->orderBy('display_order')->orderBy('id');
        $store = $storeId ? (clone $q)->where('stores.id', $storeId)->first() : $q->first();

        if (! $store) {
            AuditLogger::record('denied', module: 'procurement', pageKey: 'B10.11',
                new: ['capability' => 'store', 'store_id' => $storeId],
                reason: 'Store not in the user\'s assigned set (I-9)', user: $actor);
            throw ValidationException::withMessages([
                'store' => 'You are not assigned to that store (I-9) — ask an administrator to grant access.',
            ]);
        }

        return $store;
    }

    // --------------------------------------------------------------
    // Form feed — GRN lines with stock still returnable to a supplier

    /** GRN-anchored lines this supplier owes us stock on:
     *  qty_received − already returned > 0. Rows expose the batch the
     *  goods arrived on (the receipt's movement → batch provenance). */
    public function returnableItems(Store $store, Supplier $supplier): array
    {
        return GrnItem::query()
            ->whereHas('note', fn ($q) => $q->where('store_id', $store->id)
                ->whereHas('order', fn ($o) => $o->where('supplier_id', $supplier->id)))
            ->where('qty_received', '>', 0)
            ->with(['drug', 'movement.batch', 'note.order'])
            ->orderBy('id')
            ->get()
            ->map(function (GrnItem $gi) {
                $returned = $this->returnedQty($gi);

                return [
                    'grn_item_id' => $gi->id,
                    'grn_number' => $gi->note?->grn_number,
                    'po_number' => $gi->note?->order?->po_number,
                    'drug_id' => $gi->drug_id,
                    'drug' => $gi->drug?->label(),
                    'batch_id' => $gi->movement?->pharmacy_batch_id,
                    'batch_no' => $gi->batch_no,
                    'expires_at' => $gi->expires_at?->toDateString(),
                    'qty_received' => (float) $gi->qty_received,
                    'qty_returned' => $returned,
                    'qty_returnable' => max(0.0, (float) $gi->qty_received - $returned),
                    'unit_cost' => (float) $gi->unit_cost,
                ];
            })
            ->filter(fn ($r) => $r['qty_returnable'] > 0.0005 && $r['batch_id'])
            ->values()->all();
    }

    /** Stock already sent back against one receipt line — derived
     *  over live (non-cancelled) returns. */
    public function returnedQty(GrnItem $grnItem): float
    {
        return (float) SupplierReturnItem::where('grn_item_id', $grnItem->id)
            ->whereHas('return', fn ($q) => $q->where('status', '!=', 'cancelled'))
            ->sum('quantity');
    }

    // --------------------------------------------------------------
    // Create / update — the draft (store side opens the claim)

    /** Lines: [{grn_item_id?, drug_id?, pharmacy_batch_id?, quantity,
     *  adjustment_reason_id, note?}] — anchored lines take drug, batch
     *  and cost from the GRN item; ad-hoc lines pick store batches. */
    public function createReturn(Store $store, Supplier $supplier, array $lines, ?string $note, User $actor): SupplierReturn
    {
        $this->assertStoreAccess($store, $actor, 'create',
            'You are not assigned to this store (I-9).');
        $resolved = $this->resolveLines($store, $supplier, $lines);

        return DB::transaction(function () use ($store, $supplier, $resolved, $note, $actor) {
            $return = SupplierReturn::create([
                'rts_number' => NumberSequence::next($actor->company_id, 'RTS'),
                'supplier_id' => $supplier->id,
                'store_id' => $store->id,
                'status' => 'draft',
                'note' => $note,
                'created_by' => $actor->id,
            ]);
            $this->writeLines($return, $resolved, $actor);

            AuditLogger::record('create', $return, new: [
                'rts' => $return->rts_number, 'supplier' => $supplier->name,
                'store' => $store->code, 'lines' => count($resolved),
            ], module: 'procurement', pageKey: 'B10.11', reason: 'Supplier return drafted');

            return $return;
        });
    }

    /** Rewrite a draft's line set — old lines soft-delete so the
     *  prior version stays auditable (D-7). */
    public function updateReturn(SupplierReturn $return, array $lines, ?string $note, User $actor): SupplierReturn
    {
        $store = Store::findOrFail($return->store_id);
        $this->assertStoreAccess($store, $actor, 'edit',
            'You are not assigned to this store (I-9).');
        $supplier = Supplier::findOrFail($return->supplier_id);
        $resolved = $this->resolveLines($store, $supplier, $lines, $return->id);

        return DB::transaction(function () use ($return, $resolved, $note, $actor) {
            $r = SupplierReturn::whereKey($return->id)->lockForUpdate()->firstOrFail();
            if ($r->status !== 'draft') {
                throw ValidationException::withMessages(['return' => "Return is {$r->status} — only drafts edit."]);
            }

            $old = ['lines' => $r->items()->count(), 'note' => $r->note];
            $r->items()->delete();
            $r->forceFill(['note' => $note])->save();
            $this->writeLines($r, $resolved, $actor);

            AuditLogger::record('update', $r, old: $old, new: [
                'lines' => count($resolved), 'note' => $note,
            ], module: 'procurement', pageKey: 'B10.11', reason: 'Supplier return lines rewritten', user: $actor);

            return $r->fresh();
        });
    }

    // --------------------------------------------------------------
    // Dispatch — the custody act (Z-4: ≠ creator; posts the legs)

    public function dispatchReturn(SupplierReturn $return, User $actor): SupplierReturn
    {
        $return->refresh();
        $store = Store::findOrFail($return->store_id);
        $this->assertStoreAccess($store, $actor, 'approve',
            'You are not assigned to this store (I-9).');

        // Z-4 — the creator never dispatches their own return: goods
        // physically leave the premises and the credit claim lands on
        // this stamp, so a second pair of eyes is the control. The
        // denied audit writes OUTSIDE the tx so it survives.
        $self = (int) $return->created_by === (int) $actor->id;
        if ($self && ! $actor->hasPermission('B10.11S', 'approve')) {
            AuditLogger::record('denied', $return, new: ['capability' => 'approve'],
                module: 'procurement', pageKey: 'B10.11', user: $actor,
                reason: 'Creator cannot dispatch their own supplier return (Z-4)');
            throw ValidationException::withMessages([
                'approval' => 'You created this return — a different user must dispatch it (Z-4).',
            ]);
        }

        return DB::transaction(function () use ($return, $actor, $self) {
            $r = SupplierReturn::whereKey($return->id)->lockForUpdate()->firstOrFail();
            if ($r->status !== 'draft') {
                throw ValidationException::withMessages(['return' => "Return is {$r->status} — only drafts dispatch."]);
            }
            $store = Store::whereKey($r->store_id)->lockForUpdate()->firstOrFail(); // V-9
            $supplierName = $r->supplier?->name;
            $credit = 0.0;

            foreach ($r->items as $item) {
                // I-2/I-3/I-5 — postLocked re-verifies the batch, the
                // reason and the balances; expired/quarantined batches
                // are returnable BY DESIGN (they're why goods go back).
                $movement = $this->stock->postLocked($store, $item->drug, 'supplier_return',
                    (float) $item->quantity, $actor, [
                        'pharmacy_batch_id' => $item->pharmacy_batch_id,
                        'adjustment_reason_id' => $item->adjustment_reason_id,
                        // The dispatch SoD already ran — the dispatcher
                        // IS the second user; a requires_approval reason
                        // gets stamped by them (the stock-take pattern).
                        'approver_is_poster' => true, 'approver_id' => $actor->id,
                        'source_type' => 'supplier_return_item', 'source_id' => $item->id,
                        'note' => "Return {$r->rts_number} → {$supplierName}",
                    ]);
                $item->forceFill(['pharmacy_stock_movement_id' => $movement->id])->save();
                $credit += (float) $item->line_value;
            }

            $r->forceFill([
                'status' => 'dispatched', 'dispatched_by' => $actor->id,
                'dispatched_at' => now(), 'credit_total' => round($credit, 2),
            ])->save();

            AuditLogger::record('update', $r, old: ['status' => 'draft'], new: [
                'status' => 'dispatched', 'dispatched_by' => $actor->name,
                'credit_total' => (float) $r->credit_total,
            ], module: 'procurement', pageKey: 'B10.11',
                reason: "Dispatched {$r->rts_number}".($self ? ' (self — B10.11S override)' : ' (Z-4)'));

            // B12 GL posting hook
            app(\App\Services\GlService::class)->postFor('supplier_return.dispatched', $r, [], $actor);

            return $r->fresh();
        });
    }

    /** draft → cancelled — a mandatory reason (F-4/U-2). Once
     *  dispatched the goods left: irreversible, never cancelled. */
    public function cancelReturn(SupplierReturn $return, string $reason, User $actor): SupplierReturn
    {
        $return->refresh();
        $store = Store::findOrFail($return->store_id);
        $this->assertStoreAccess($store, $actor, 'void',
            'You are not assigned to this store (I-9).');
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A cancel reason is required.']);
        }

        return DB::transaction(function () use ($return, $reason, $actor) {
            $r = SupplierReturn::whereKey($return->id)->lockForUpdate()->firstOrFail();
            if ($r->status !== 'draft') {
                throw ValidationException::withMessages(['return' => "Return is {$r->status} — only drafts cancel."]);
            }
            $r->forceFill([
                'status' => 'cancelled', 'cancelled_by' => $actor->id,
                'cancelled_at' => now(), 'cancel_reason' => $reason,
            ])->save();

            AuditLogger::record('void', $r, old: ['status' => 'draft'], new: [
                'status' => 'cancelled', 'cancel_reason' => $reason,
            ], module: 'procurement', pageKey: 'B10.11', reason: $reason, user: $actor);

            return $r->fresh();
        });
    }

    // --------------------------------------------------------------
    // Credit settlement — the return's claim offsets supplier bills

    /** Apply open credit against one of the supplier's cleared
     *  invoices — a leg, never an edit (F-10). The invoice rolls to
     *  paid when money + credit cover its total. */
    public function applyCredit(SupplierReturn $return, SupplierInvoice $invoice,
        float $amount, User $actor): SupplierCreditApplication
    {
        if ($return->status !== 'dispatched') {
            throw ValidationException::withMessages(['return' => "Return is {$return->status} — only dispatched returns carry credit."]);
        }
        if ((int) $invoice->supplier_id !== (int) $return->supplier_id) {
            throw ValidationException::withMessages(['invoice' => 'The invoice belongs to a different supplier.']);
        }
        if ((int) $invoice->branch_id !== (int) $return->branch_id
            || (int) $invoice->company_id !== (int) $return->company_id) {
            throw ValidationException::withMessages(['invoice' => 'The invoice belongs to another facility.']);
        }
        if (! in_array($invoice->status, ['matched'], true)) {
            throw ValidationException::withMessages([
                'invoice' => "Invoice is {$invoice->status} — credit applies only to invoices cleared for payment.",
            ]);
        }
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Amount must be positive.']);
        }

        return DB::transaction(function () use ($return, $invoice, $amount, $actor) {
            $r = SupplierReturn::whereKey($return->id)->lockForUpdate()->firstOrFail();
            $inv = SupplierInvoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail(); // V-9
            $open = $r->creditOpen();
            $due = $inv->balanceDue();
            if ($amount > $open + 0.005) {
                throw ValidationException::withMessages([
                    'amount' => "Only {$open} of this return's credit is still open.",
                ]);
            }
            if ($amount > $due + 0.005) {
                throw ValidationException::withMessages([
                    'amount' => "Amount exceeds the invoice's outstanding balance of {$due}.",
                ]);
            }

            $leg = SupplierCreditApplication::create([
                'supplier_return_id' => $r->id,
                'supplier_invoice_id' => $inv->id,
                'amount' => round($amount, 2),
                'created_by' => $actor->id,
            ]);

            if ($inv->balanceDue() <= 0.005) {
                $inv->forceFill(['status' => 'paid'])->save(); // settled — money + credit cover it
            }

            AuditLogger::record('create', $leg, new: [
                'rts' => $r->rts_number, 'invoice' => $inv->sinv_number,
                'amount' => (float) $leg->amount, 'invoice_status' => $inv->fresh()->status,
            ], module: 'procurement', pageKey: 'B10.11', reason: 'Return credit applied', user: $actor);

            return $leg;
        });
    }

    /** Supplier paid the open credit back in cash — a status stamp,
     *  not a money document (inbound money is B12's home). Mandatory
     *  note captures the supplier's reference. */
    public function recordRefund(SupplierReturn $return, string $note, User $actor): SupplierReturn
    {
        if (trim($note) === '') {
            throw ValidationException::withMessages(['note' => 'A refund note/reference is required.']);
        }

        return DB::transaction(function () use ($return, $note, $actor) {
            $r = SupplierReturn::whereKey($return->id)->lockForUpdate()->firstOrFail();
            if ($r->status !== 'dispatched') {
                throw ValidationException::withMessages(['return' => "Return is {$r->status} — no credit to refund."]);
            }
            $open = $r->creditOpen();
            if ($open <= 0.004) {
                throw ValidationException::withMessages(['return' => 'No open credit remains on this return.']);
            }
            $r->forceFill([
                'refund_amount' => $open, 'refund_note' => $note,
                'refunded_by' => $actor->id, 'refunded_at' => now(),
            ])->save();

            AuditLogger::record('update', $r, old: ['credit_open' => $open], new: [
                'refund_amount' => (float) $r->refund_amount, 'refund_note' => $note,
            ], module: 'procurement', pageKey: 'B10.11', reason: 'Supplier refunded the return credit', user: $actor);

            return $r->fresh();
        });
    }

    /** The supplier refuses the claim — writing the credit off is a
     *  Z-4 act vs the dispatcher who crystallised it (denied audit
     *  outside the tx), with a mandatory reason. */
    public function writeOffCredit(SupplierReturn $return, string $reason, User $actor): SupplierReturn
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A write-off reason is required.']);
        }
        $return->refresh();
        $anchor = $return->dispatched_by ?? $return->created_by;
        $self = (int) $anchor === (int) $actor->id;
        if ($self && ! $actor->hasPermission('B10.11S', 'approve')) {
            AuditLogger::record('denied', $return, new: ['capability' => 'approve'],
                module: 'procurement', pageKey: 'B10.11', user: $actor,
                reason: 'Dispatcher cannot write off their own return credit (Z-4)');
            throw ValidationException::withMessages([
                'approval' => 'You dispatched this return — a different user must write off its credit (Z-4).',
            ]);
        }

        return DB::transaction(function () use ($return, $reason, $actor) {
            $r = SupplierReturn::whereKey($return->id)->lockForUpdate()->firstOrFail();
            if ($r->status !== 'dispatched') {
                throw ValidationException::withMessages(['return' => "Return is {$r->status} — no credit to write off."]);
            }
            $open = $r->creditOpen();
            if ($open <= 0.004) {
                throw ValidationException::withMessages(['return' => 'No open credit remains on this return.']);
            }
            $r->forceFill([
                'writeoff_amount' => $open, 'writeoff_reason' => $reason,
                'writtenoff_by' => $actor->id, 'writtenoff_at' => now(),
            ])->save();

            AuditLogger::record('update', $r, old: ['credit_open' => $open], new: [
                'writeoff_amount' => (float) $r->writeoff_amount, 'writeoff_reason' => $reason,
            ], module: 'procurement', pageKey: 'B10.11', reason: $reason, user: $actor);

            return $r->fresh();
        });
    }

    // --------------------------------------------------------------
    // Internals

    /** Validate + resolve submitted lines into persistable rows.
     *  Anchored lines derive drug/batch/cost from the GRN item and
     *  cap at received − already returned; ad-hoc lines take an
     *  explicit store batch at batch cost. */
    protected function resolveLines(Store $store, Supplier $supplier, array $lines, ?int $exceptReturnId = null): array
    {
        if (empty($lines)) {
            throw ValidationException::withMessages(['lines' => 'A return needs at least one line.']);
        }

        $resolved = [];
        foreach ($lines as $l) {
            $qty = (float) ($l['quantity'] ?? 0);
            if ($qty <= 0) {
                throw ValidationException::withMessages(['lines' => 'Every line needs a positive quantity.']);
            }
            $reasonId = $l['adjustment_reason_id'] ?? null;
            $reason = $reasonId ? StockAdjustmentReason::find($reasonId) : null;
            if (! $reason || ! $reason->active) {
                throw ValidationException::withMessages(['lines' => 'Every line needs a valid return reason (I-5).']);
            }

            if (! empty($l['grn_item_id'])) {
                $gi = GrnItem::with(['movement', 'note.order'])->find($l['grn_item_id']);
                if (! $gi || (int) $gi->note?->store_id !== (int) $store->id
                    || (int) $gi->note?->order?->supplier_id !== (int) $supplier->id) {
                    throw ValidationException::withMessages(['lines' => 'A receipt line does not belong to this store/supplier.']);
                }
                $returned = (float) SupplierReturnItem::where('grn_item_id', $gi->id)
                    ->when($exceptReturnId, fn ($q) => $q->where('supplier_return_id', '!=', $exceptReturnId))
                    ->whereHas('return', fn ($q) => $q->where('status', '!=', 'cancelled'))
                    ->sum('quantity');
                $returnable = (float) $gi->qty_received - $returned;
                if ($qty > $returnable + 0.0005) {
                    throw ValidationException::withMessages([
                        'lines' => "Only {$returnable} of {$gi->drug?->label()} is still returnable on {$gi->note?->grn_number}.",
                    ]);
                }
                $batchId = $gi->movement?->pharmacy_batch_id;
                if (! $batchId) {
                    throw ValidationException::withMessages(['lines' => 'That receipt line produced no stock batch.']);
                }
                $drugId = $gi->drug_id;
                $cost = (float) $gi->unit_cost;
            } else {
                $drug = Drug::find($l['drug_id'] ?? 0);
                if (! $drug) {
                    throw ValidationException::withMessages(['lines' => 'Unknown drug on a line.']);
                }
                $batch = PharmacyBatch::where('store_id', $store->id)->find($l['pharmacy_batch_id'] ?? 0);
                if (! $batch || (int) $batch->drug_id !== (int) $drug->id) {
                    throw ValidationException::withMessages(['lines' => 'That batch does not hold this drug in this store.']);
                }
                $batchId = $batch->id;
                $drugId = $drug->id;
                $cost = (float) $batch->unit_cost;
            }

            // Fail fast — postLocked re-checks at dispatch anyway, but
            // a draft that can't dispatch is noise on the worklist.
            $batchBal = (float) PharmacyStockMovement::where('pharmacy_batch_id', $batchId)->sum('quantity');
            if ($batchBal < $qty && ! $store->allow_negative) {
                throw ValidationException::withMessages([
                    'lines' => "Batch holds {$batchBal} — can't plan a return of {$qty} (I-3).",
                ]);
            }

            $resolved[] = [
                'grn_item_id' => $gi->id ?? null,
                'drug_id' => $drugId,
                'pharmacy_batch_id' => $batchId,
                'quantity' => $qty,
                'unit_cost' => $cost,
                'line_value' => round($qty * $cost, 2),
                'adjustment_reason_id' => $reason->id,
                'note' => $l['note'] ?? null,
            ];
        }

        return $resolved;
    }

    protected function writeLines(SupplierReturn $return, array $resolved, User $actor): void
    {
        foreach ($resolved as $l) {
            SupplierReturnItem::create($l + [
                'supplier_return_id' => $return->id,
                'created_by' => $actor->id,
            ]);
        }
    }

    /** I-9 hard check — writes the denied audit before throwing so it
     *  survives any enclosing rollback. */
    protected function assertStoreAccess(Store $store, User $actor, string $capability, string $message): void
    {
        if (! $store->hasAssignedUser($actor)) {
            AuditLogger::record('denied', $store, new: ['capability' => $capability],
                module: 'procurement', pageKey: 'B10.11', user: $actor,
                reason: "{$message} — {$actor->name} on {$store->code}");
            throw ValidationException::withMessages(['store' => $message]);
        }
    }
}
