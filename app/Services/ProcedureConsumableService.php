<?php

namespace App\Services;

use App\Models\Drug;
use App\Models\PharmacyBatch;
use App\Models\PharmacyStockMovement;
use App\Models\Procedure;
use App\Models\ProcedureOrderItem;
use App\Models\ProcedureOrderItemUsage;
use App\Models\StockReturnReason;
use App\Models\Store;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/** B4.10 — consumable deduction: a performed procedure pulls the
 *  materials it used out of stock. Consumables are `drugs` rows flagged
 *  `is_consumable` — batches, expiry, FEFO and reorder ride the existing
 *  pharmacy machinery; usage posts as `usage` legs tagged
 *  source_type=procedure_order_item (I-1), inside the caller's
 *  transaction (V-9).
 *
 *  Semantics:
 *    kitFor        — the catalogue kit: complete-dialog prefill.
 *    storeFor      — the room's attached store, else the branch's
 *                    procedure-type store (A2.8).
 *    recordUsage   — writes `procedure_order_item_usages` rows and
 *                    posts the DELTA to the ledger: an increase draws
 *                    more `usage` (manual batch with reason, else
 *                    FEFO); a decrease posts `return_in` back into the
 *                    batch the usage last drew from (D-7 — corrections
 *                    append, never edit). Frozen once the item reaches
 *                    `documented` — the record's submission seals the
 *                    materials list. Billing is the caller's next step:
 *                    `ChargeService::reconcileProcedureConsumables`
 *                    adjusts the package invoice to the confirmed
 *                    actuals in the same tx.
 *
 *  Shortfall policy — the room's care can't be un-done, so `complete`
 *  never blocks on stock: on an `allow_negative` store the uncovered
 *  remainder rides the newest issuable batch (the negative balance IS
 *  the replenish signal, I-3); otherwise what FEFO covered posts and
 *  the rest flags `stock_short` on the usage row. No issuable batch at
 *  all → the row is written short, no leg — the stock desk reconciles
 *  (B8.6 shows the flag via the usage rows / zero balance). */
class ProcedureConsumableService
{
    public function __construct(protected PharmacyStockService $stock)
    {
    }

    /** The procedure's active kit — the materials-block prefill. */
    public function kitFor(Procedure $procedure): array
    {
        return $procedure->consumables()
            ->where('active', true)
            ->with('drug:id,name,strength,dosage_form_id')
            ->orderBy('sort_order')->orderBy('id')
            ->get()
            ->map(fn ($c) => [
                'drug_id' => $c->drug_id,
                'drug' => $c->drug?->label(),
                'default_qty' => (float) $c->default_qty,
                'unit' => $c->unit_label,
                'required' => (bool) $c->required,
                'billable' => (bool) $c->billable,
            ])->all();
    }

    /** Where the item's usage posts — room's attached store first,
     *  else the branch's procedure store. */
    public function storeFor(ProcedureOrderItem $item): ?Store
    {
        return $item->room?->store ?? Store::procedureForBranch($item->branch_id);
    }

    /** Serialized usage state for the worklist row / record desk. */
    public function usageFor(ProcedureOrderItem $item): array
    {
        return $item->usages()
            ->with('drug:id,name,strength,dosage_form_id')
            ->orderBy('id')->get()
            ->map(fn ($u) => [
                'drug_id' => $u->drug_id,
                'drug' => $u->drug?->label(),
                'qty_used' => (float) $u->qty_used,
                'stock_short' => (bool) $u->stock_short,
            ])->all();
    }

    /**
     * Record actual usage for an item — upserts usage rows and posts
     * the delta legs. Caller holds the item lock inside a transaction
     * (`complete` runs both in one).
     *
     * @param  array<int, array{drug_id:int, qty_used:float, batch_id?:int, pick_reason?:string}>  $lines
     * @return array{posted: int, short: string[]}
     */
    public function recordUsage(ProcedureOrderItem $item, array $lines, User $actor): array
    {
        if (! in_array($item->status, ['in_progress', 'done'], true)) {
            throw ValidationException::withMessages([
                'materials' => "Materials freeze once documentation starts — this item is {$item->status}.",
            ]);
        }

        $store = $this->storeFor($item);
        if (! $store) {
            throw ValidationException::withMessages([
                'materials' => 'No consumables store configured — link one on the room or flag a branch procedure store (A2.8).',
            ]);
        }
        // I-9 — the poster must be a member of the store it draws from.
        if (! $store->hasAssignedUser($actor)) {
            throw ValidationException::withMessages([
                'materials' => "You aren't assigned to {$store->name} (I-9) — store access is granted in A2.8.",
            ]);
        }

        $short = [];
        $posted = 0;
        $seen = [];
        foreach ($lines as $i => $line) {
            $drug = Drug::forBranch($item->branch_id)
                ->where('is_consumable', true)->where('active', true)
                ->find($line['drug_id'] ?? 0);
            if (! $drug) {
                throw ValidationException::withMessages([
                    "materials.{$i}" => 'Not a valid consumable for this branch.',
                ]);
            }
            if (in_array($drug->id, $seen, true)) {
                throw ValidationException::withMessages([
                    "materials.{$i}" => "{$drug->label()} is listed twice — merge the quantities.",
                ]);
            }
            $seen[] = $drug->id;

            $qty = round((float) ($line['qty_used'] ?? 0), 3);
            if ($qty < 0) {
                throw ValidationException::withMessages([
                    "materials.{$i}" => 'Quantity used cannot be negative.',
                ]);
            }

            $usage = $item->usages()->where('drug_id', $drug->id)->first();
            $have = $usage ? (float) $usage->qty_used : 0.0;
            $delta = round($qty - $have, 3);
            $rowShort = false;

            if ($delta > 0) {
                $uncovered = $this->postDraw($item, $drug, $store, $delta, $line, $actor);
                $rowShort = $uncovered > 0;
                if ($rowShort) {
                    $short[] = $drug->label();
                }
            } elseif ($delta < 0) {
                $this->postReturn($item, $drug, $store, -$delta, $actor);
            } else {
                $rowShort = $usage ? (bool) $usage->stock_short : false;   // no delta — keep the flag
            }

            if ($qty === 0.0 && ! $usage) {
                continue;   // confirmed zero on a never-used line — no row
            }
            $usage = $item->usages()->updateOrCreate(
                ['drug_id' => $drug->id],
                ['qty_used' => $qty, 'stock_short' => $rowShort]);
            $posted++;
        }

        return ['posted' => $posted, 'short' => $short];
    }

    /** Draw $qty out — FEFO legs first; shortfall rides the newest
     *  issuable batch on allow_negative stores, else stays short.
     *  Returns the quantity that could NOT be posted. */
    protected function postDraw(ProcedureOrderItem $item, Drug $drug, Store $store, float $qty, array $line, User $actor): float
    {
        $source = ['source_type' => ProcedureOrderItem::class, 'source_id' => $item->id];

        // Manual batch pick — same contract as the dispense desk: a
        // reason is mandatory when bypassing FEFO (I-2).
        if ($batchId = ($line['batch_id'] ?? null)) {
            if (blank($line['pick_reason'] ?? null)) {
                throw ValidationException::withMessages([
                    'pick_reason' => 'Manual batch picks bypass FEFO — a reason is required (I-2).',
                ]);
            }
            $batch = PharmacyBatch::where('store_id', $store->id)
                ->where('drug_id', $drug->id)->findOrFail($batchId);   // S-7 re-verify
            $this->stock->postLocked($store, $drug, 'usage', $qty, $actor,
                $source + ['batch' => $batch, 'note' => $line['pick_reason']]);

            return 0.0;
        }

        // FEFO legs across positive issuable batches.
        $need = $qty;
        $issuable = collect($this->stock->batchBalances($store, $drug))->filter->isIssuable();
        foreach ($issuable as $batch) {
            if ($need <= 0) {
                break;
            }
            $take = min($need, (float) $batch->qty);
            if ($take > 0) {
                $this->stock->postLocked($store, $drug, 'usage', $take, $actor,
                    $source + ['batch' => $batch, 'note' => 'FEFO']);
                $need -= $take;
            }
        }
        if ($need <= 0) {
            return 0.0;
        }

        // Shortfall — borrow on the newest issuable batch when the
        // store allows negative (the negative balance is the signal);
        // no issuable batch at all → the remainder stays short.
        if ($store->allow_negative) {
            $anchor = $issuable->sortByDesc('received_at')->first()
                ?? PharmacyBatch::where('store_id', $store->id)->where('drug_id', $drug->id)
                    ->where('active', true)->where('quarantined', false)
                    ->orderByDesc('received_at')->get()
                    ->first(fn ($b) => $b->isIssuable());
            if ($anchor) {
                $this->stock->postLocked($store, $drug, 'usage', $need, $actor,
                    $source + ['batch' => $anchor, 'note' => 'Usage exceeded stock — borrowed (I-3)']);

                return 0.0;
            }
        }

        return $need;
    }

    /** Correct a usage line downwards — return_in into the batch the
     *  usage last drew from, capped at what was actually POSTED (a
     *  stock_short line can't return stock it never drew); falls back to
     *  the newest issuable batch, then a batch-less leg (drug-level
     *  balance still restores). */
    protected function postReturn(ProcedureOrderItem $item, Drug $drug, Store $store, float $qty, User $actor): void
    {
        $posted = abs((float) PharmacyStockMovement::where('source_type', ProcedureOrderItem::class)
            ->where('source_id', $item->id)->where('drug_id', $drug->id)
            ->whereIn('type', ['usage', 'return_in'])->sum('quantity'));
        $qty = min($qty, $posted);
        if ($qty <= 0) {
            return;   // nothing was ever drawn — nothing to put back
        }

        $last = PharmacyStockMovement::where('source_type', ProcedureOrderItem::class)
            ->where('source_id', $item->id)->where('drug_id', $drug->id)
            ->where('type', 'usage')->whereNotNull('pharmacy_batch_id')
            ->latest('id')->first();

        $batch = $last?->batch
            ?? collect($this->stock->batchBalances($store, $drug))->filter->isIssuable()->first();

        $reason = StockReturnReason::where('restock', true)->where('active', true)->orderBy('id')->first();

        $this->stock->postLocked($store, $drug, 'return_in', $qty, $actor, [
            'batch' => $batch,
            'return_reason_id' => $reason?->id,
            'source_type' => ProcedureOrderItem::class,
            'source_id' => $item->id,
            'note' => 'Usage correction — returned to shelf',
        ]);
    }
}
