<?php

namespace App\Services;

use App\Models\Drug;
use App\Models\NumberSequence;
use App\Models\StockAdjustmentReason;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\StockTransferLeg;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B10.7 — inter-store transfers: the custody handoff.
 *
 *  draft        created by a source-assigned user (I-9); editable window
 *  dispatched   FEFO picks post `transfer_out` legs at source — each leg
 *               carries batch_no/expiry/unit_cost from the picked batch
 *  received     a DIFFERENT user (Z-4, B10.7S override) assigned to the
 *               DESTINATION store confirms per-leg quantities; each leg
 *               posts the FULL dispatched qty as `transfer_in` into the
 *               matching destination batch (I-2 find-or-create), then a
 *               reasoned `adjustment` write-off for any shortage — so
 *               nothing hangs "in transit" unaccounted and transit loss
 *               is a real ledger event with an I-5 master reason.
 *  part_received same flow, some legs short.
 *  cancelled    draft only, mandatory reason (F-1/U-2).
 *
 *  Store locks follow the established V-9 order: document row first,
 *  then the one store being written. I-9 denied audits are written
 *  OUTSIDE the transaction so they survive the rollback. */
class StockTransferService
{
    public function __construct(protected PharmacyStockService $stock) {}

    // --------------------------------------------------------------
    // Create — the draft (source side opens the request)

    /** @param  array<int, array{drug_id:int, quantity:float}>  $items */
    public function createTransfer(Store $source, Store $destination, array $items, ?string $note, User $actor): StockTransfer
    {
        $this->assertStoreAccess($source, $actor, 'create',
            'You are not assigned to the source store (I-9).');

        if ($source->id === $destination->id) {
            throw ValidationException::withMessages(['destination_store_id' => 'Source and destination must differ.']);
        }
        if (! $destination->active) {
            throw ValidationException::withMessages(['destination_store_id' => 'Destination store is inactive.']);
        }
        if (empty($items)) {
            throw ValidationException::withMessages(['items' => 'A transfer needs at least one line.']);
        }
        foreach ($items as $l) {
            if ((float) ($l['quantity'] ?? 0) <= 0) {
                throw ValidationException::withMessages(['items' => 'Quantities must be positive.']);
            }
            if (! Drug::find($l['drug_id'] ?? 0)) {
                throw ValidationException::withMessages(['items' => 'Unknown drug on a line.']);
            }
        }

        return DB::transaction(function () use ($source, $destination, $items, $note, $actor) {
            $transfer = StockTransfer::create([
                'trn_number' => NumberSequence::next($actor->company_id, 'TRN'),
                'source_store_id' => $source->id,
                'destination_store_id' => $destination->id,
                'status' => 'draft',
                'note' => $note,
                'created_by' => $actor->id,
            ]);

            foreach ($items as $l) {
                StockTransferItem::create([
                    'stock_transfer_id' => $transfer->id,
                    'drug_id' => $l['drug_id'],
                    'qty_requested' => (float) $l['quantity'],
                ]);
            }

            AuditLogger::record('create', $transfer, new: [
                'trn' => $transfer->trn_number, 'lines' => count($items),
                'source' => $source->code, 'destination' => $destination->code,
            ], module: 'procurement', pageKey: 'B10.7', reason: 'Transfer drafted');

            return $transfer;
        });
    }

    // --------------------------------------------------------------
    // Dispatch — FEFO picks leave the source store (I-9 source side)

    public function dispatchTransfer(StockTransfer $transfer, User $actor): StockTransfer
    {
        $transfer->refresh();
        $source = Store::findOrFail($transfer->source_store_id);
        $this->assertStoreAccess($source, $actor, 'create',
            'You are not assigned to the source store (I-9).');

        return DB::transaction(function () use ($transfer, $actor) {
            $t = StockTransfer::whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            if ($t->status !== 'draft') {
                throw ValidationException::withMessages(['transfer' => "Transfer is {$t->status} — only drafts dispatch."]);
            }

            $source = Store::whereKey($t->source_store_id)->lockForUpdate()->firstOrFail(); // V-9
            $destCode = $t->destinationStore?->code;

            foreach ($t->items as $item) {
                $need = (float) $item->qty_requested;
                // I-2/I-3 — FEFO picks throw when issuable stock can't cover.
                foreach ($this->stock->fefoPicks($source, $item->drug, $need) as $pick) {
                    $batch = $pick['batch'];
                    $leg = StockTransferLeg::create([
                        'stock_transfer_item_id' => $item->id,
                        'source_pharmacy_batch_id' => $batch->id,
                        'batch_no' => $batch->batch_no,
                        'expires_at' => $batch->expires_at,
                        'unit_cost' => $batch->unit_cost,
                        'qty_dispatched' => $pick['quantity'],
                    ]);
                    $this->stock->postLocked($source, $item->drug, 'transfer_out', $pick['quantity'], $actor, [
                        'batch' => $batch,
                        'source_type' => 'stock_transfer_leg', 'source_id' => $leg->id,
                        'note' => "Transfer {$t->trn_number} → {$destCode}",
                    ]);
                }
                $item->forceFill(['qty_dispatched' => $need])->save();
            }

            $t->forceFill([
                'status' => 'dispatched', 'dispatched_by' => $actor->id, 'dispatched_at' => now(),
            ])->save();

            AuditLogger::record('update', $t, old: ['status' => 'draft'], new: [
                'status' => 'dispatched', 'dispatched_by' => $actor->name,
            ], module: 'procurement', pageKey: 'B10.7', reason: "Dispatched {$t->trn_number}");

            return $t->fresh();
        });
    }

    // --------------------------------------------------------------
    // Receive — the destination confirms custody (Z-4: ≠ dispatcher)

    /** @param  array<int, float>  $legReceipts  leg_id ⇒ qty physically arrived */
    public function receiveTransfer(StockTransfer $transfer, array $legReceipts,
        ?int $shortageReasonId, ?int $approverId, User $actor): StockTransfer
    {
        $transfer->refresh();
        $dest = Store::findOrFail($transfer->destination_store_id);
        $this->assertStoreAccess($dest, $actor, 'approve',
            'You are not assigned to the destination store (I-9).');

        // Z-4 — custody SoD: the receiver can't be the dispatcher unless
        // the role holds the B10.7S override. Outside tx → audit survives.
        $self = (int) $transfer->dispatched_by === (int) $actor->id;
        if ($self && ! $actor->hasPermission('B10.7S', 'approve')) {
            AuditLogger::record('denied', $transfer, new: ['capability' => 'approve'],
                module: 'procurement', pageKey: 'B10.7', user: $actor,
                reason: 'You dispatched this transfer — a different user must receive it (Z-4).');
            throw ValidationException::withMessages([
                'receipt' => 'You dispatched this transfer — a different user must receive it (Z-4).',
            ]);
        }

        if ($transfer->status !== 'dispatched') {
            throw ValidationException::withMessages(['transfer' => "Transfer is {$transfer->status} — only dispatched transfers receive."]);
        }

        return DB::transaction(function () use ($transfer, $legReceipts, $shortageReasonId, $approverId, $actor, $self) {
            $t = StockTransfer::whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            if ($t->status !== 'dispatched') {
                throw ValidationException::withMessages(['transfer' => "Transfer is {$t->status} — only dispatched transfers receive."]);
            }

            $dest = Store::whereKey($t->destination_store_id)->lockForUpdate()->firstOrFail(); // V-9
            $srcCode = $t->sourceStore?->code;
            $anyShort = false;

            foreach ($t->items as $item) {
                $itemReceived = 0.0;
                foreach ($item->legs as $leg) {
                    $dispatched = (float) $leg->qty_dispatched;
                    $received = array_key_exists($leg->id, $legReceipts)
                        ? (float) $legReceipts[$leg->id]
                        : $dispatched; // untouched legs default to full receipt

                    if ($received < 0 || $received > $dispatched + 0.0005) {
                        throw ValidationException::withMessages([
                            'legs' => "Leg {$leg->id}: received must be between 0 and dispatched ({$dispatched}).",
                        ]);
                    }
                    $shortage = round($dispatched - $received, 3);

                    // Full dispatched qty enters destination custody, then
                    // the shortage writes back out with a reason — the
                    // loss is an explicit ledger leg, not a silent gap.
                    $movement = $this->stock->receiveLocked($dest, $item->drug, [
                        'quantity' => $dispatched,
                        'batch_no' => $leg->batch_no,
                        'expires_at' => $leg->expires_at?->toDateString(),
                        'unit_cost' => $leg->unit_cost,
                        'supplier_id' => $leg->sourceBatch?->supplier_id,
                        'source_type' => 'stock_transfer_leg', 'source_id' => $leg->id,
                        'note' => "Transfer {$t->trn_number} ← {$srcCode}",
                    ], $actor, 'transfer_in');

                    $legUpdates = [
                        'destination_pharmacy_batch_id' => $movement->pharmacy_batch_id,
                        'qty_received' => $received,
                    ];

                    if ($shortage > 0) {
                        $anyShort = true;
                        $reason = $shortageReasonId ? StockAdjustmentReason::find($shortageReasonId) : null;
                        if (! $reason || ! $reason->active) {
                            throw ValidationException::withMessages([
                                'shortage_reason_id' => 'A shortage needs a stock-adjustment reason (I-5).',
                            ]);
                        }
                        $this->stock->postLocked($dest, $item->drug, 'adjustment', $shortage, $actor, [
                            'batch' => $movement->batch,
                            'direction' => 'out',
                            'adjustment_reason_id' => $reason->id,
                            'approver_id' => $approverId,
                            'source_type' => 'stock_transfer_leg', 'source_id' => $leg->id,
                            'note' => "In-transit shortage on {$t->trn_number}",
                        ]);
                        $legUpdates['shortage_reason_id'] = $reason->id;
                    }

                    $leg->forceFill($legUpdates)->save();
                    $itemReceived += $received;
                }
                $item->forceFill(['qty_received' => $itemReceived])->save();
            }

            $status = $anyShort ? 'part_received' : 'received';
            $t->forceFill([
                'status' => $status, 'received_by' => $actor->id, 'received_at' => now(),
            ])->save();

            AuditLogger::record('approve', $t, old: ['status' => 'dispatched'], new: [
                'status' => $status, 'received_by' => $actor->name,
            ], module: 'procurement', pageKey: 'B10.7',
                reason: "Received {$t->trn_number}".($self ? ' (self — B10.7S override)' : ' (custody Z-4)'));

            return $t->fresh();
        });
    }

    // --------------------------------------------------------------
    // Cancel — draft only, mandatory reason (F-1/U-2)

    public function cancelTransfer(StockTransfer $transfer, string $reason, User $actor): StockTransfer
    {
        $transfer->refresh();
        $source = Store::findOrFail($transfer->source_store_id);
        $this->assertStoreAccess($source, $actor, 'void',
            'You are not assigned to the source store (I-9).');

        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A cancel reason is required.']);
        }

        return DB::transaction(function () use ($transfer, $reason, $actor) {
            $t = StockTransfer::whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            if ($t->status !== 'draft') {
                throw ValidationException::withMessages(['transfer' => "Transfer is {$t->status} — dispatched stock can't be cancelled (receive it and transfer back)."]);
            }

            $t->forceFill([
                'status' => 'cancelled', 'cancelled_by' => $actor->id,
                'cancelled_at' => now(), 'cancel_reason' => $reason,
            ])->save();

            AuditLogger::record('void', $t, old: ['status' => 'draft'], new: [
                'status' => 'cancelled', 'reason' => $reason,
            ], module: 'procurement', pageKey: 'B10.7', reason: "Cancelled {$t->trn_number}");

            return $t->fresh();
        });
    }

    // --------------------------------------------------------------
    // internals

    /** I-9 gate with a denied audit — callers run it BEFORE opening a
     *  transaction so the audit survives the rollback. */
    protected function assertStoreAccess(Store $store, User $actor, string $capability, string $message): void
    {
        if ($store->hasAssignedUser($actor)) {
            return;
        }
        AuditLogger::record('denied', $store, new: [
            'capability' => $capability, 'store' => $store->code,
        ], module: 'procurement', pageKey: 'B10.7', user: $actor, reason: $message);
        throw ValidationException::withMessages(['store' => $message.' — ask an administrator to grant access.']);
    }
}
