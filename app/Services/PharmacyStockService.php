<?php

namespace App\Services;

use App\Models\ControlledDrugRegister;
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
    protected const OUT_TYPES = ['issue', 'dispense', 'usage', 'return_writeoff', 'transfer_out', 'expiry_writeoff', 'supplier_return'];

    /** Types that need an A8.22 adjustment reason. */
    protected const ADJUSTMENT_REASON_TYPES = ['adjustment', 'expiry_writeoff', 'supplier_return'];

    // ------------------------------------------------------------------
    // Reads — all derived from the ledger, never stored state.

    /** On-hand balance of a drug in a store (I-1). */
    public function balanceFor(Store $store, Drug $drug): float
    {
        return (float) PharmacyStockMovement::where('store_id', $store->id)
            ->where('drug_id', $drug->id)
            ->sum('quantity');
    }

    /** I-7 — resolve each movement's provenance (source_type + source_id
     *  → the posting document) into a {label,url} the UI can link:
     *  grn_item → PO, dispense legs → their dispensation, transfer legs
     *  → TRN, indent items → IND. Batch-loads, never N+1.
     *  @return array<int, array{label: ?string, url: ?string}> keyed by movement id. */
    public function sourceMap(\Illuminate\Support\Collection $movements): array
    {
        $grnItems = \App\Models\GrnItem::whereIn('id', $movements->where('source_type', 'grn_item')->pluck('source_id'))
            ->with('note:id,grn_number,purchase_order_id')->get()->keyBy('id');
        $dispItems = \App\Models\DispensationItem::whereIn('id', $movements->where('source_type', 'dispensation_item')->pluck('source_id'))
            ->get()->keyBy('id');
        $trnLegs = \App\Models\StockTransferLeg::whereIn('id', $movements->where('source_type', 'stock_transfer_leg')->pluck('source_id'))
            ->with('item:id,stock_transfer_id', 'item.transfer:id,trn_number')->get()->keyBy('id');
        $indItems = \App\Models\DepartmentIndentItem::whereIn('id', $movements->where('source_type', 'indent_item')->pluck('source_id'))
            ->with('indent:id,indent_number')->get()->keyBy('id');
        $stkItems = \App\Models\StockTakeItem::whereIn('id', $movements->where('source_type', 'stock_take_item')->pluck('source_id'))
            ->with('take:id,take_number')->get()->keyBy('id');
        $rtsItems = \App\Models\SupplierReturnItem::whereIn('id', $movements->where('source_type', 'supplier_return_item')->pluck('source_id'))
            ->with('return:id,rts_number')->get()->keyBy('id');
        $procItems = \App\Models\ProcedureOrderItem::whereIn('id', $movements->where('source_type', \App\Models\ProcedureOrderItem::class)->pluck('source_id'))
            ->with('procedure:id,name')->get()->keyBy('id');

        $map = [];
        foreach ($movements as $m) {
            $source = null;
            if ($m->source_type === 'grn_item' && ($gi = $grnItems->get($m->source_id))) {
                $source = ['label' => $gi->note?->grn_number, 'url' => $gi->note?->purchase_order_id
                    ? '/procurement/orders/'.$gi->note->purchase_order_id : null];
            } elseif ($m->source_type === 'dispensation_item' && ($di = $dispItems->get($m->source_id))) {
                $source = ['label' => 'Dispensation #'.$di->dispensation_id, 'url' => null];
            } elseif ($m->source_type === 'stock_transfer_leg' && ($sl = $trnLegs->get($m->source_id))) {
                $source = ['label' => $sl->item?->transfer?->trn_number,
                    'url' => $sl->item?->stock_transfer_id ? '/transfers/'.$sl->item->stock_transfer_id : null];
            } elseif ($m->source_type === 'indent_item' && ($ii = $indItems->get($m->source_id))) {
                $source = ['label' => $ii->indent?->indent_number,
                    'url' => $ii->department_indent_id ? '/indents/'.$ii->department_indent_id : null];
            } elseif ($m->source_type === 'stock_take_item' && ($si = $stkItems->get($m->source_id))) {
                $source = ['label' => $si->take?->take_number,
                    'url' => $si->stock_take_id ? '/stock-takes/'.$si->stock_take_id : null];
            } elseif ($m->source_type === 'supplier_return_item' && ($ri = $rtsItems->get($m->source_id))) {
                $source = ['label' => $ri->return?->rts_number,
                    'url' => $ri->supplier_return_id ? '/supplier-returns/'.$ri->supplier_return_id : null];
            } elseif ($m->source_type === \App\Models\ProcedureOrderItem::class && ($pi = $procItems->get($m->source_id))) {
                $source = ['label' => ($pi->procedure?->name ?? 'Procedure').' · item #'.$pi->id, 'url' => null];
            }
            $map[$m->id] = $source;
        }

        return $map;
    }

    /** Per-batch balances for a drug in a store, FEFO-ordered. */
    public function batchBalances(Store $store, Drug $drug): array
    {
        return PharmacyBatch::where('store_id', $store->id)
            ->where('drug_id', $drug->id)
            ->select('pharmacy_batches.*')
            ->with(['supplier:id,name', 'bin:id,code,name'])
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

    /** I-9 (strict) — the actor must be assigned to the store. Entry
     *  points call this BEFORE opening their transaction so the denied
     *  audit survives; postLocked re-checks (no audit — it runs inside
     *  a caller's transaction that a throw would roll back). */
    protected function assertStoreAccess(Store $store, User $actor, bool $deniedAudit): void
    {
        if ($store->hasAssignedUser($actor)) {
            return;
        }
        if ($deniedAudit) {
            AuditLogger::record('denied', $store, new: [
                'capability' => 'stock', 'store' => $store->code,
            ], module: 'pharmacy', pageKey: 'B8.6',
                reason: "User {$actor->name} is not assigned to this store (I-9)", user: $actor);
        }
        throw ValidationException::withMessages([
            'store' => 'You are not assigned to this store (I-9) — ask an administrator to grant access.',
        ]);
    }

    /** Receive stock: find-or-create the batch, then post +receipt. */
    public function receive(Store $store, Drug $drug, array $data, User $actor): PharmacyStockMovement
    {
        $this->assertStoreAccess($store, $actor, true); // I-9 — before the tx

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

        $this->assertStoreAccess($store, $actor, true); // I-9 — before the tx

        return DB::transaction(function () use ($store, $drug, $type, $qty, $data, $actor) {
            $store = Store::whereKey($store->id)->lockForUpdate()->firstOrFail(); // V-9

            if ($type === 'receipt') {
                return $this->receiveLocked($store, $drug, $data, $actor);
            }

            return $this->postLocked($store, $drug, $type, $qty, $actor, $data);
        });
    }

    /** The locked receive path (batch find-or-create + post) — same
     *  contract as postLocked(): callers hold the tx + store lock.
     *  $type is 'receipt' or 'transfer_in' (B10.7). */
    public function receiveLocked(Store $store, Drug $drug, array $data, User $actor, string $type = 'receipt'): PharmacyStockMovement
    {
        if (! in_array($type, ['receipt', 'transfer_in'], true)) {
            throw ValidationException::withMessages(['type' => 'receiveLocked only posts receipt/transfer_in.']);
        }
        $batchNo = trim((string) ($data['batch_no'] ?? ''));
        if ($batchNo === '') {
            throw ValidationException::withMessages(['batch_no' => 'Batch number is required on receipt (I-2).']);
        }

        $batch = PharmacyBatch::firstOrCreate(
            ['store_id' => $store->id, 'drug_id' => $drug->id, 'batch_no' => $batchNo],
            [
                'expires_at' => $data['expires_at'] ?? null,
                'received_at' => now()->toDateString(),
                'bin_id' => $data['bin_id'] ?? null,
            ]
        );

        // A8.21 — an explicit bin on a re-receipt is a put-away move.
        if (! $batch->wasRecentlyCreated && array_key_exists('bin_id', $data)
            && $batch->bin_id !== ($data['bin_id'] ?? null)) {
            $batch->forceFill(['bin_id' => $data['bin_id']])->save();
        }

        // I-2 — one batch number means one expiry date. Re-receiving the
        // same batch_no with a DIFFERENT expiry would silently mask the
        // true (usually earlier) date under FEFO — reject, don't merge.
        if (! $batch->wasRecentlyCreated && ! empty($data['expires_at'])) {
            $stated = \Illuminate\Support\Carbon::parse($data['expires_at'])->toDateString();
            if ($batch->expires_at?->toDateString() !== $stated) {
                throw ValidationException::withMessages([
                    'expires_at' => "Batch {$batchNo} already exists expiring "
                        .($batch->expires_at?->toDateString() ?? 'never')
                        ." — can't re-receive it as {$stated} (I-2).",
                ]);
            }
        }
        if ($data['supplier_id'] ?? null) {
            $batch->supplier_id = $data['supplier_id'];
        }
        if (isset($data['unit_cost'])) {
            $batch->unit_cost = $data['unit_cost'];
        }
        if ($batch->isDirty()) {
            $batch->save();
        }

        // A8.3/B10 — a priced purchase receipt refreshes the catalogue's
        // reference cost (Option B). Transfers are excluded: a carried
        // leg cost isn't a new purchase price.
        if ($type === 'receipt' && isset($data['unit_cost'])) {
            $drug->syncCostPrice((float) $data['unit_cost'], $actor,
                $data['page_key'] ?? 'B8.6');
        }

        return $this->postLocked($store, $drug, $type, (float) $data['quantity'], $actor,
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
        $this->assertStoreAccess($store, $actor, false); // I-9 — invariant re-check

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
            // $data['approver_is_poster'] (stock take): the SoD already ran
            // at the document level (counter ≠ approver) — the posting
            // actor IS the approver and gets stamped, not blocked.
            $approverIsPoster = (bool) ($data['approver_is_poster'] ?? false);
            if ($reason->requires_approval || $approverIsPoster) {
                $approverId = $approverIsPoster
                    ? ($data['approver_id'] ?? $actor->id)
                    : ($data['approver_id'] ?? null);
                $approver = $approverId ? User::find($approverId) : null;
                if (! $approver) {
                    throw ValidationException::withMessages([
                        'approver_id' => 'This reason requires a second approving user (Z-4).',
                    ]);
                }
                if ($approver->id === $actor->id && ! $approverIsPoster) {
                    throw ValidationException::withMessages([
                        'approver_id' => 'Separation of duty — the approver must be a different user (Z-4).',
                    ]);
                }
                if ($approver->company_id !== $actor->company_id || ! $approver->isActive()) {
                    throw ValidationException::withMessages([
                        'approver_id' => 'Approver must be an active user of this company (Z-4).',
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
            if (! $batch->isIssuable() && ! in_array($type, ['expiry_writeoff', 'adjustment', 'supplier_return'], true)) {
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

        // I-10 — every controlled-drug movement lands in the register:
        // dispense legs and all stock-ops legs (receipt, issue,
        // adjustment, write-off, returns, cancels) alike, so the
        // register reconciles against the ledger one-for-one.
        if ($drug->controlled) {
            ControlledDrugRegister::create([
                'store_id' => $store->id,
                'drug_id' => $drug->id,
                'pharmacy_batch_id' => $batch?->id,
                'pharmacy_stock_movement_id' => $movement->id,
                'type' => $type,
                'quantity' => $signed,
                'balance_after' => $batch
                    ? (float) PharmacyStockMovement::where('pharmacy_batch_id', $batch->id)->sum('quantity')
                    : $this->balanceFor($store, $drug),
                'pharmacist_id' => $actor->id,
                'dispensation_item_id' => $data['register_item_id'] ?? null,
                'patient_id' => $data['register_patient_id'] ?? null,
                'prescriber_id' => $data['register_prescriber_id'] ?? null,
                'witness_id' => $data['register_witness_id'] ?? null,
                'note' => $data['note'] ?? null,
            ]);
        }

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
        $this->assertStoreAccess($batch->store, $actor, true); // I-9

        $old = $batch->quarantined;
        $batch->forceFill(['quarantined' => $flag])->save();

        AuditLogger::record('update', $batch,
            old: ['quarantined' => $old], new: ['quarantined' => $flag, 'note' => $note],
            module: 'pharmacy', pageKey: 'B8.6',
            reason: ($flag ? 'Quarantined' : 'Released')." batch {$batch->batch_no}");

        return $batch;
    }
}
