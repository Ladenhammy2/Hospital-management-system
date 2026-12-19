<?php

namespace App\Services;

use App\Models\Drug;
use App\Models\PharmacyBatch;
use App\Models\PharmacyStockMovement;
use App\Models\StockAdjustmentReason;
use App\Models\StockTake;
use App\Models\StockTakeItem;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B10.10 — stock take / physical count.
 *
 *  open → submitted → approved; open|submitted → cancelled.
 *
 *  Create snapshots every live batch in the store into take items
 *  (system_qty frozen — I-1 derived). The counter fills counted_qty,
 *  submits (all lines counted, variance stamped, adjustment reason
 *  chosen — I-5). A supervisor approves (Z-4 — the counter can never
 *  approve, B10.10S override stamps the audit): each non-zero
 *  variance posts an 'adjustment' movement tagged
 *  source_type='stock_take_item' (I-7 deep-link), under take→store
 *  lock (V-9). Found stock the ledger doesn't know joins as a
 *  system_qty=0 line whose batch is created at approval (I-2).
 *  Only one ACTIVE take per store — two concurrent counts would
 *  disagree on the shelf. */
class StockTakeService
{
    /** I-9 — store access, denied-audited when $deniedAudit (called
     *  outside the tx so the audit survives a rollback). */
    protected function assertStoreAccess(Store $store, User $actor, bool $deniedAudit = false): void
    {
        if ($store->hasAssignedUser($actor)) {
            return;
        }
        if ($deniedAudit) {
            AuditLogger::record('denied', $store, new: [
                'capability' => 'stock_take', 'store' => $store->code,
            ], module: 'inventory', pageKey: 'B10.10',
                reason: "User {$actor->name} is not assigned to this store (I-9)", user: $actor);
        }
        throw ValidationException::withMessages([
            'store' => 'You are not assigned to this store (I-9) — ask an administrator to grant access.',
        ]);
    }

    /** Every verb on a take re-verifies the actor's store access (I-9). */
    protected function assertTakeAccess(StockTake $take, User $actor): void
    {
        $this->assertStoreAccess($take->store, $actor, true);
    }

    /** Open a take: freeze a batch-level snapshot of the store. Only
     *  one ACTIVE take per store — a second open/submitted count on the
     *  same shelf would produce irreconcilable variances. */
    public function createTake(Store $store, ?string $note, User $actor): StockTake
    {
        $this->assertStoreAccess($store, $actor, true); // I-9 before tx

        return DB::transaction(function () use ($store, $note, $actor) {
            $store = Store::whereKey($store->id)->lockForUpdate()->firstOrFail(); // V-9

            if (StockTake::where('store_id', $store->id)
                ->whereIn('status', StockTake::ACTIVE)->exists()) {
                throw ValidationException::withMessages([
                    'store' => 'A stock take is already in progress for this store — finish or cancel it first.',
                ]);
            }

            $take = StockTake::create([
                'take_number' => \App\Models\NumberSequence::next($actor->company_id, 'STK'),
                'store_id' => $store->id,
                'status' => 'open',
                'note' => $note,
            ]);

            // Snapshot — every batch still holding stock (any issuability:
            // expired/quarantined stock is still physically on the shelf).
            $balances = PharmacyStockMovement::where('store_id', $store->id)
                ->whereNotNull('pharmacy_batch_id')
                ->selectRaw('pharmacy_batch_id, SUM(quantity) as qty')
                ->groupBy('pharmacy_batch_id')
                ->havingRaw('SUM(quantity) != 0')
                ->pluck('qty', 'pharmacy_batch_id');

            $batches = PharmacyBatch::whereIn('id', $balances->keys())->get()->keyBy('id');

            foreach ($balances as $batchId => $qty) {
                $batch = $batches->get($batchId);
                if (! $batch) {
                    continue; // batch row vanished — nothing to count
                }
                StockTakeItem::create([
                    'stock_take_id' => $take->id,
                    'drug_id' => $batch->drug_id,
                    'pharmacy_batch_id' => $batch->id,
                    'batch_no' => $batch->batch_no,
                    'expires_at' => $batch->expires_at,
                    'system_qty' => (float) $qty,
                ]);
            }

            AuditLogger::record('create', $take, new: [
                'take' => $take->take_number, 'store' => $store->name,
                'lines' => $balances->count(),
            ], module: 'inventory', pageKey: 'B10.10',
                reason: "Stock take opened on {$store->name}", user: $actor);

            return $take;
        });
    }

    /** Record counted quantities while the take is open. $counts is
     *  [item_id => counted]; $found is a list of {drug_id, batch_no,
     *  expires_at?, counted} for shelf stock the snapshot doesn't know
     *  (system_qty = 0). Negative counts reject; unknown items 404. */
    public function recordCounts(StockTake $take, array $counts, array $found, User $actor): StockTake
    {
        $this->assertTakeAccess($take, $actor); // I-9 before tx

        return DB::transaction(function () use ($take, $counts, $found, $actor) {
            $take = StockTake::whereKey($take->id)->lockForUpdate()->firstOrFail(); // V-9
            if ($take->status !== 'open') {
                throw ValidationException::withMessages([
                    'take' => "Take is {$take->status} — counts only change while open.",
                ]);
            }

            $items = $take->items()->get()->keyBy('id');
            foreach ($counts as $itemId => $counted) {
                $item = $items->get((int) $itemId);
                if (! $item) {
                    throw ValidationException::withMessages(['lines' => 'One of the lines is not on this take.']);
                }
                if (! is_numeric($counted) || (float) $counted < 0) {
                    throw ValidationException::withMessages([
                        'lines' => "Count for {$item->drug->label()} must be zero or more.",
                    ]);
                }
                $item->forceFill(['counted_qty' => (float) $counted])->save();
            }

            foreach ($found as $line) {
                $drugId = (int) ($line['drug_id'] ?? 0);
                $batchNo = trim((string) ($line['batch_no'] ?? ''));
                $counted = (float) ($line['counted'] ?? -1);
                if (! $drugId || $batchNo === '' || $counted < 0) {
                    throw ValidationException::withMessages([
                        'lines' => 'Found-stock lines need a drug, a batch number and a non-negative count.',
                    ]);
                }
                $drug = Drug::find($drugId);
                if (! $drug) {
                    throw ValidationException::withMessages(['lines' => 'Unknown drug on a found-stock line.']);
                }
                // If the batch already exists in this store's ledger it
                // belongs on the snapshot grid, not as a "found" line.
                $known = PharmacyBatch::where('store_id', $take->store_id)
                    ->where('drug_id', $drugId)->where('batch_no', $batchNo)->first();
                if ($known && $items->firstWhere('pharmacy_batch_id', $known->id)) {
                    throw ValidationException::withMessages([
                        'lines' => "Batch {$batchNo} is already on the count sheet.",
                    ]);
                }
                $item = StockTakeItem::create([
                    'stock_take_id' => $take->id,
                    'drug_id' => $drugId,
                    'pharmacy_batch_id' => $known?->id, // may exist with zero balance — reuse it
                    'batch_no' => $batchNo,
                    'expires_at' => $line['expires_at'] ?? $known?->expires_at,
                    'system_qty' => 0,
                    'counted_qty' => $counted,
                ]);
                $items->push($item);
            }

            AuditLogger::record('update', $take, new: [
                'counted_lines' => $take->items()->whereNotNull('counted_qty')->count(),
                'found_lines' => count($found),
            ], module: 'inventory', pageKey: 'B10.10',
                reason: 'Count sheet updated', user: $actor);

            return $take->fresh();
        });
    }

    /** Submit the count: every line must be counted; variance stamped
     *  per line; the I-5 variance reason is chosen here (the counter
     *  explains what they found). */
    public function submitTake(StockTake $take, int $adjustmentReasonId, User $actor): StockTake
    {
        $this->assertTakeAccess($take, $actor); // I-9 before tx

        $reason = StockAdjustmentReason::find($adjustmentReasonId);
        if (! $reason || ! $reason->active) {
            throw ValidationException::withMessages([
                'adjustment_reason_id' => 'A valid variance reason is required (I-5).',
            ]);
        }

        return DB::transaction(function () use ($take, $reason, $actor) {
            $take = StockTake::whereKey($take->id)->lockForUpdate()->firstOrFail(); // V-9
            if ($take->status !== 'open') {
                throw ValidationException::withMessages([
                    'take' => "Take is {$take->status} — already submitted.",
                ]);
            }

            $items = $take->items()->get();
            $uncounted = $items->whereNull('counted_qty');
            if ($uncounted->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'lines' => "{$uncounted->count()} line(s) still uncounted — count every batch before submitting.",
                ]);
            }

            foreach ($items as $item) {
                $item->forceFill([
                    'variance_qty' => round((float) $item->counted_qty - (float) $item->system_qty, 2),
                ])->save();
            }

            $take->forceFill([
                'status' => 'submitted',
                'adjustment_reason_id' => $reason->id,
                'submitted_by' => $actor->id,
                'submitted_at' => now(),
            ])->save();

            $variance = $items->where('variance_qty', '!=', 0)->count();
            AuditLogger::record('update', $take, old: ['status' => 'open'], new: [
                'status' => 'submitted', 'lines' => $items->count(),
                'variance_lines' => $variance, 'reason' => $reason->name,
            ], module: 'inventory', pageKey: 'B10.10',
                reason: "Count submitted — {$variance} variance line(s)", user: $actor);

            return $take;
        });
    }

    /** Approve: post every non-zero variance as an 'adjustment'
     *  movement tagged to its take line (I-7). Z-4 — the counter can't
     *  approve their own count; B10.10S overrides (audit stamped).
     *  Take → store lock order (V-9). */
    public function approveTake(StockTake $take, User $actor): StockTake
    {
        $this->assertTakeAccess($take, $actor); // I-9 before tx

        // Z-4 OUTSIDE the tx — the denied audit must survive rollback.
        $self = (int) $take->submitted_by === (int) $actor->id;
        if ($self && ! $actor->hasPermission('B10.10S', 'approve')) {
            AuditLogger::record('denied', $take, new: ['capability' => 'approve'],
                module: 'inventory', pageKey: 'B10.10', user: $actor,
                reason: 'Counter cannot approve their own stock take (Z-4)');
            throw ValidationException::withMessages([
                'approval' => 'You counted this take — a supervisor must approve it (Z-4).',
            ]);
        }

        return DB::transaction(function () use ($take, $actor, $self) {
            $take = StockTake::whereKey($take->id)->lockForUpdate()->firstOrFail(); // V-9
            $store = Store::whereKey($take->store_id)->lockForUpdate()->firstOrFail();
            if ($take->status !== 'submitted') {
                throw ValidationException::withMessages([
                    'take' => $take->status === 'open'
                        ? 'Count not submitted yet — submit before approving.'
                        : "Take is {$take->status} — already resolved.",
                ]);
            }

            $reasonId = $take->adjustment_reason_id;
            $posted = 0;
            foreach ($take->items()->where('posted', false)->get() as $item) {
                $variance = (float) $item->variance_qty;
                if (abs($variance) < 0.005) {
                    $item->forceFill(['posted' => true])->save();
                    continue;
                }

                $batch = $item->pharmacy_batch_id ? $item->batch : null;
                if (! $batch && $variance > 0) {
                    // Found stock — create the batch so provenance stays
                    // batch-level (I-2). Surplus without a batch row can't
                    // exist in the ledger any other way.
                    $batch = PharmacyBatch::firstOrCreate(
                        ['store_id' => $store->id, 'drug_id' => $item->drug_id, 'batch_no' => $item->batch_no],
                        ['expires_at' => $item->expires_at, 'received_at' => now()->toDateString()]
                    );
                }
                if (! $batch) {
                    throw ValidationException::withMessages([
                        'lines' => "Line {$item->drug->label()} ({$item->batch_no}) has no batch — can't post a shortage against nothing (I-2).",
                    ]);
                }

                $movement = app(PharmacyStockService::class)->postLocked(
                    $store, $item->drug, 'adjustment', abs($variance), $actor,
                    [
                        'direction' => $variance > 0 ? 'in' : 'out',
                        'batch' => $batch,
                        'adjustment_reason_id' => $reasonId,
                        'approver_is_poster' => true, // Z-4 ran at the take level
                        'source_type' => 'stock_take_item',
                        'source_id' => $item->id,
                        'note' => "Stock take {$take->take_number}: counted {$item->counted_qty} vs system {$item->system_qty}",
                    ]
                );
                $item->forceFill([
                    'posted' => true,
                    'pharmacy_batch_id' => $batch->id,
                ])->save();
                $posted++;
            }

            $take->forceFill([
                'status' => 'approved',
                'approved_by' => $actor->id,
                'approved_at' => now(),
            ])->save();

            AuditLogger::record('update', $take, old: ['status' => 'submitted'], new: [
                'status' => 'approved', 'posted_lines' => $posted,
            ], module: 'inventory', pageKey: 'B10.10',
                reason: 'Stock take approved'.($self ? ' (self — B10.10S override)' : ''),
                user: $actor);

            return $take;
        });
    }

    /** Cancel an unresolved take — mandatory reason, audited (U-2). */
    public function cancelTake(StockTake $take, string $reason, User $actor): StockTake
    {
        $this->assertTakeAccess($take, $actor); // I-9 before tx

        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A cancel reason is mandatory.']);
        }

        return DB::transaction(function () use ($take, $reason, $actor) {
            $take = StockTake::whereKey($take->id)->lockForUpdate()->firstOrFail(); // V-9
            if (! $take->isActive()) {
                throw ValidationException::withMessages([
                    'take' => "Take is {$take->status} — already resolved.",
                ]);
            }

            $old = ['status' => $take->status];
            $take->forceFill([
                'status' => 'cancelled',
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
                'cancel_reason' => trim($reason),
            ])->save();

            AuditLogger::record('update', $take, old: $old, new: [
                'status' => 'cancelled', 'reason' => trim($reason),
            ], module: 'inventory', pageKey: 'B10.10',
                reason: 'Stock take cancelled', user: $actor);

            return $take;
        });
    }
}
