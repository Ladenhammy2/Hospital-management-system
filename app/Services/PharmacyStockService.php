<?php

namespace App\Services;

use App\Models\Drug;
use App\Models\PharmacyBatch;
use App\Models\PharmacyStockMovement;
use App\Models\StockAdjustmentReason;
use App\Models\StockReturnReason;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B8 — the pharmacy stock ledger.
 *
 *  I-1  balances are SUM(movements.quantity) — never a column.
 *  I-2  batch + expiry tracked; issuing is FEFO by default; expired or
 *       quarantined batches reject every outward type.
 *  I-3  negative stock rejected unless store.allow_negative.
 *  I-5  adjustment/return/write-off types carry a master reason;
 *       reasons flagged requires_approval need approved_by = a user
 *       different from the poster (Z-4).
 *  I-9/S-2  callers pass the branch's own pharmacy store resolved
 *       server-side (Store::pharmacyForBranch) — never a client id.
 *  V-9  the store row is locked for the whole movement, serializing
 *       all stock writes per store.
 */
class PharmacyStockService
{
    /** Public movement types — 'dispense' is service-internal only. */
    public const MANUAL_TYPES = ['receipt', 'issue', 'adjustment', 'expiry_writeoff'];

    /** Types that draw stock down (checked against the I-3 guard);
     *  'adjustment' is handled separately via $data['direction']. */
    protected const OUT_TYPES = ['issue', 'dispense', 'return_writeoff', 'transfer_out', 'expiry_writeoff'];

    /** Types that need an A8.22 adjustment reason. */
    protected const ADJUSTMENT_REASON_TYPES = ['adjustment', 'expiry_writeoff'];

    // ------------------------------------------------------------------
    // Reads — all derived from the ledger, never stored state.

    /** On-hand balance of a drug in a store (I-1). */
    public function balanceFor(Store $store, Drug $drug): float
    {
        return (float) PharmacyStockMovement::where('store_id', $store->id)
            ->where('drug_id', $drug->id)
            ->sum('quantity');
    }

    /** Per-batch balances for a drug in a store, FEFO-ordered. */
    public function batchBalances(Store $store, Drug $drug): array
    {
        return PharmacyBatch::where('store_id', $store->id)
            ->where('drug_id', $drug->id)
            ->select('pharmacy_batches.*')
            ->selectSub(
                PharmacyStockMovement::whereColumn('pharmacy_batch_id', 'pharmacy_batches.id')
                    ->selectRaw('COALESCE(SUM(quantity),0)'),
                'qty'
            )
            ->get()
            ->filter(fn (PharmacyBatch $b) => (float) $b->qty > 0)
            ->sortBy(fn (PharmacyBatch $b) => $b->expires_at?->toDateString() ?? '9999')
            ->values()
            ->all();
    }

    /** FEFO pick list covering $qty — skips expired/quarantined/inactive
     *  batches (I-2). Throws when total issuable stock < $qty. */
    public function fefoPicks(Store $store, Drug $drug, float $qty): array
    {
        $picks = [];
        $need = $qty;

        foreach ($this->batchBalances($store, $drug) as $batch) {
            if (! $batch->isIssuable()) {
                continue;
            }
            $take = min($need, (float) $batch->qty);
            $picks[] = ['batch' => $batch, 'quantity' => $take];
            $need -= $take;
            if ($need <= 0) {
                return $picks;
            }
        }

        throw ValidationException::withMessages([
            'quantity' => "Only {$this->issuableBalance($store, $drug)} issuable units of {$drug->label()} — check batches (I-2/I-3).",
        ]);
    }

    /** Issuable (non-expired, non-quarantined) stock only. */
    public function issuableBalance(Store $store, Drug $drug): float
    {
        $total = 0.0;
        foreach ($this->batchBalances($store, $drug) as $batch) {
            if ($batch->isIssuable()) {
                $total += (float) $batch->qty;
            }
        }
        return $total;
    }

    /** Batches expiring within $days or already expired, balance > 0. */
    public function expiring(Store $store, int $days): array
    {
        $cutoff = now()->addDays($days)->toDateString();

        return PharmacyBatch::where('store_id', $store->id)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $cutoff)
            ->select('pharmacy_batches.*')
            ->selectSub(
                PharmacyStockMovement::whereColumn('pharmacy_batch_id', 'pharmacy_batches.id')
                    ->selectRaw('COALESCE(SUM(quantity),0)'),
                'qty'
            )
            ->with('drug:id,name,strength,dosage_form_id')
            ->get()
            ->filter(fn (PharmacyBatch $b) => (float) $b->qty > 0)
            ->sortBy('expires_at')
            ->values()
            ->all();
    }

    // ------------------------------------------------------------------
    // Writes — every mutation is locked, reasoned and audited.

    /** Receive stock: find-or-create the batch, then post +receipt. */
    public function receive(Store $store, Drug $drug, array $data, User $actor): PharmacyStockMovement
    {
        return DB::transaction(function () use ($store, $drug, $data, $actor) {
            $store = Store::whereKey($store->id)->lockForUpdate()->firstOrFail(); // V-9

            return $this->receiveLocked($store, $drug, $data, $actor);
        });
    }

    /** Generic outward/inward movement with reason enforcement (I-5). */
    public function move(Store $store, Drug $drug, string $type, float $qty, array $data, User $actor): PharmacyStockMovement
    {
        if (! in_array($type, self::MANUAL_TYPES, true)) {
            throw ValidationException::withMessages(['type' => 'Movement type must be receipt, issue, adjustment or expiry write-off.']);
        }

        return DB::transaction(function () use ($store, $drug, $type, $qty, $data, $actor) {
            $store = Store::whereKey($store->id)->lockForUpdate()->firstOrFail(); // V-9

            if ($type === 'receipt') {
                return $this->receiveLocked($store, $drug, $data, $actor);
            }

            return $this->postLocked($store, $drug, $type, $qty, $actor, $data);
        });
    }

    /** Internal: the locked receive path (batch find-or-create + post). */
    protected function receiveLocked(Store $store, Drug $drug, array $data, User $actor): PharmacyStockMovement
    {
        $batchNo = trim((string) ($data['batch_no'] ?? ''));
        if ($batchNo === '') {
            throw ValidationException::withMessages(['batch_no' => 'Batch number is required on receipt (I-2).']);
        }

        $batch = PharmacyBatch::firstOrCreate(
            ['store_id' => $store->id, 'drug_id' => $drug->id, 'batch_no' => $batchNo],
            [
                'expires_at' => $data['expires_at'] ?? null,
                'received_at' => now()->toDateString(),
            ]
        );
        if ($data['supplier_id'] ?? null) {
            $batch->supplier_id = $data['supplier_id'];
        }
        if (isset($data['unit_cost'])) {
            $batch->unit_cost = $data['unit_cost'];
        }
        if ($batch->isDirty()) {
            $batch->save();
        }

        return $this->postLocked($store, $drug, 'receipt', (float) $data['quantity'], $actor,
            ['batch' => $batch] + $data);
    }

    /**
     * The locked posting core — called only inside a transaction that
     * already holds the store row lock. Enforces I-2/I-3/I-5/Z-4 and
     * writes the audited movement.
     *
     * $data: batch (PharmacyBatch), batch_id, adjustment_reason_id,
     *        return_reason_id, approver_id, source_type, source_id, note
     */
    public function postLocked(Store $store, Drug $drug, string $type, float $qty, User $actor, array $data = []): PharmacyStockMovement
    {
        if (! in_array($type, PharmacyStockMovement::TYPES, true)) {
            throw ValidationException::withMessages(['type' => 'Unknown movement type.']);
        }
        if ($qty <= 0) {
            throw ValidationException::withMessages(['quantity' => 'Quantity must be positive — the type sets direction.']);
        }

        $isOut = $type === 'adjustment'
            ? ($data['direction'] ?? 'out') !== 'in'
            : in_array($type, self::OUT_TYPES, true);
        $signed = $isOut ? -$qty : $qty;

        // I-5 — master reason mandatory on adjustment/write-off types.
        $adjReasonId = null;
        if (in_array($type, self::ADJUSTMENT_REASON_TYPES, true)) {
            $adjReasonId = $data['adjustment_reason_id'] ?? null;
            $reason = $adjReasonId ? StockAdjustmentReason::find($adjReasonId) : null;
            if (! $reason || ! $reason->active) {
                throw ValidationException::withMessages([
                    'adjustment_reason_id' => 'A valid adjustment reason is required (I-5).',
                ]);
            }
            // Z-4 — flagged reasons need a second user's approval stamp.
            if ($reason->requires_approval) {
                $approverId = $data['approver_id'] ?? null;
                $approver = $approverId ? User::find($approverId) : null;
                if (! $approver) {
                    throw ValidationException::withMessages([
                        'approver_id' => 'This reason requires a second approving user (Z-4).',
                    ]);
                }
                if ($approver->id === $actor->id) {
                    throw ValidationException::withMessages([
                        'approver_id' => 'Separation of duty — the approver must be a different user (Z-4).',
                    ]);
                }
                $data['approved_by'] = $approver->id;
            }
        }

        // Batch guard — outward types can't touch expired/quarantined.
        $batch = $data['batch'] ?? null;
        if (! $batch && ($data['pharmacy_batch_id'] ?? null)) {
            $batch = PharmacyBatch::where('store_id', $store->id)->findOrFail($data['pharmacy_batch_id']);
        }
        if ($isOut) {
            if (! $batch) {
                throw ValidationException::withMessages(['pharmacy_batch_id' => 'Outward movements need a batch (I-2).']);
            }
            if ($batch->drug_id !== $drug->id) {
                throw ValidationException::withMessages(['pharmacy_batch_id' => 'Batch belongs to a different drug.']);
            }
            if (! $batch->isIssuable() && $type !== 'expiry_writeoff' && $type !== 'adjustment') {
                $why = $batch->quarantined ? 'quarantined' : 'expired';
                throw ValidationException::withMessages([
                    'pharmacy_batch_id' => "Batch {$batch->batch_no} is {$why} — it can't be issued (I-2).",
                ]);
            }
            $batchBal = (float) PharmacyStockMovement::where('pharmacy_batch_id', $batch->id)->sum('quantity');
            if ($batchBal < $qty && ! $store->allow_negative) {
                throw ValidationException::withMessages([
                    'quantity' => "Batch {$batch->batch_no} holds {$batchBal} — can't take {$qty} (I-3).",
                ]);
            }
        }

        // I-3 — the drug-level guard.
        if ($isOut && ! $store->allow_negative && $this->balanceFor($store, $drug) < $qty) {
            throw ValidationException::withMessages([
                'quantity' => "Only {$this->balanceFor($store, $drug)} units of {$drug->label()} on hand (I-3).",
            ]);
        }

        $movement = PharmacyStockMovement::create([
            'store_id' => $store->id,
            'drug_id' => $drug->id,
            'pharmacy_batch_id' => $batch?->id,
            'type' => $type,
            'quantity' => $signed,
            'adjustment_reason_id' => $adjReasonId,
            'return_reason_id' => $data['return_reason_id'] ?? null,
            'source_type' => $data['source_type'] ?? null,
            'source_id' => $data['source_id'] ?? null,
            'note' => $data['note'] ?? null,
            'approved_by' => $data['approved_by'] ?? null,
        ]);

        AuditLogger::record('create', $movement, new: [
            'store' => $store->name, 'drug' => $drug->label(), 'type' => $type,
            'quantity' => $signed, 'batch' => $batch?->batch_no,
            'approved_by' => $movement->approved_by, 'by' => $actor->name,
        ], module: 'pharmacy', pageKey: 'B8.6', reason: "{$drug->label()}: {$type} {$signed}");

        return $movement;
    }

    /** Toggle a batch's quarantine flag — quality hold, audited. */
    public function setQuarantined(PharmacyBatch $batch, bool $flag, ?string $note, User $actor): PharmacyBatch
    {
        $old = $batch->quarantined;
        $batch->forceFill(['quarantined' => $flag])->save();

        AuditLogger::record('update', $batch,
            old: ['quarantined' => $old], new: ['quarantined' => $flag, 'note' => $note],
            module: 'pharmacy', pageKey: 'B8.6',
            reason: ($flag ? 'Quarantined' : 'Released')." batch {$batch->batch_no}");

        return $batch;
    }
}
