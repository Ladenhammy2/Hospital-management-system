<?php

namespace App\Services;

use App\Models\Drug;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseRequisition;
use App\Models\PurchaseRequisitionItem;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** B10.12 — reorder alerts: a fully derived worklist. An alert is the
 *  CURRENT stock state (issuable balance ≤ reorder_level) — nothing is
 *  persisted, so a receipt drops the drug off the list naturally.
 *
 *  Each row carries its in-flight procurement state (open PRQ lines and
 *  PO lines with remaining qty) so a buyer can't double-order; the
 *  one-click action drafts a B10.1 requisition at suggested qty
 *  `reorder_level × 2 − issuable` — tops back above the trigger. */
class ReorderAlertService
{
    /** PRQ statuses that still hold the line open. */
    protected const OPEN_PRQ = ['draft', 'submitted', 'approved'];
    /** PO statuses with goods still inbound. */
    protected const OPEN_PO = ['draft', 'pending_approval', 'approved', 'sent', 'part_received'];

    public function __construct(
        protected PharmacyStockService $stock,
        protected ProcurementService $procurement,
    ) {}

    /** Deficient drugs per store the actor is assigned to (I-9). */
    public function alertsFor(User $actor): Collection
    {
        $alerts = collect();

        foreach ($actor->assignedStores()->where('active', true)->orderBy('display_order')->orderBy('id')->get() as $store) {
            $candidates = Drug::forBranch($actor->branch_id)->where('active', true)
                ->whereNotNull('reorder_level')->where('reorder_level', '>', 0)
                ->with('dosageForm:id,name')->orderBy('name')->get();
            if ($candidates->isEmpty()) {
                continue;
            }

            $deficient = $candidates->map(function (Drug $d) use ($store) {
                $issuable = $this->stock->issuableBalance($store, $d);

                return [
                    'drug' => $d,
                    'issuable' => $issuable,
                    'reorder_level' => (float) $d->reorder_level,
                    'low' => $issuable <= (float) $d->reorder_level,
                ];
            })->filter(fn ($r) => $r['low']);
            if ($deficient->isEmpty()) {
                continue;
            }

            $open = $this->openProcurement($store, $deficient->pluck('drug.id')->all());

            foreach ($deficient as $row) {
                $inFlight = $open[$row['drug']->id] ?? null;
                $alerts->push([
                    'drug_id' => $row['drug']->id,
                    'drug' => $row['drug']->label(),
                    'controlled' => (bool) $row['drug']->controlled,
                    'store_id' => $store->id,
                    'store' => $store->name,
                    'balance' => $row['issuable'],
                    'reorder_level' => $row['reorder_level'],
                    'suggested_qty' => $this->suggestedQty($row['reorder_level'], $row['issuable']),
                    'severity' => $row['issuable'] <= 0 ? 'critical' : 'low',
                    'in_flight' => $inFlight, // ['ref' => 'PO-000123', 'url' => '...'] | null
                ]);
            }
        }

        return $alerts->sortBy([['severity', 'asc'], ['drug', 'asc']])->values(); // critical < low alphabetically
    }

    /** Draft a PRQ covering the still-deficient, uncovered drugs the
     *  caller picked. Returns [requisition, skipped drug names]. */
    public function draftRequisition(Store $store, array $drugIds, User $actor): array
    {
        // I-9 — the requisition lives under the actor's store access.
        if (! $store->hasAssignedUser($actor)) {
            AuditLogger::record('denied', $store, new: ['capability' => 'create', 'store' => $store->code],
                module: 'procurement', pageKey: 'B10.12', user: $actor,
                reason: 'User is not assigned to this store (I-9)');
            throw ValidationException::withMessages([
                'store' => 'You are not assigned to this store (I-9).',
            ]);
        }

        $drugs = Drug::forBranch($actor->branch_id)->where('active', true)
            ->whereNotNull('reorder_level')->whereIn('id', $drugIds)->get();
        if ($drugs->isEmpty()) {
            throw ValidationException::withMessages(['drugs' => 'No reorderable drugs selected.']);
        }

        $open = $this->openProcurement($store, $drugs->pluck('id')->all());
        $lines = [];
        $skipped = [];
        foreach ($drugs as $d) {
            $issuable = $this->stock->issuableBalance($store, $d);
            if (isset($open[$d->id])) {
                $skipped[] = "{$d->label()} ({$open[$d->id]['ref']} in flight)";
                continue;
            }
            if ($issuable > (float) $d->reorder_level) {
                $skipped[] = "{$d->label()} (back above reorder level)";
                continue;
            }
            $lines[] = [
                'drug_id' => $d->id,
                'quantity' => $this->suggestedQty((float) $d->reorder_level, $issuable),
                'note' => "Reorder alert: {$issuable} issuable vs level {$d->reorder_level}",
            ];
        }

        if (empty($lines)) {
            throw ValidationException::withMessages([
                'drugs' => 'Nothing to reorder — '.implode('; ', $skipped),
            ]);
        }

        // No supplier yet — the system draft leaves the vendor choice
        // to the buyer at PO time (manual requisitions require one).
        $req = $this->procurement->createRequisition($store, null, $lines, null,
            'Raised from reorder alerts (B10.12)', $actor);

        AuditLogger::record('create', $req, new: [
            'prq' => $req->requisition_number, 'lines' => count($lines), 'skipped' => $skipped,
        ], module: 'procurement', pageKey: 'B10.12', reason: 'Requisition drafted from reorder alerts');

        return [$req, $skipped];
    }

    // --------------------------------------------------------------
    // internals

    protected function suggestedQty(float $reorderLevel, float $issuable): float
    {
        return max(1.0, round($reorderLevel * 2 - $issuable, 3));
    }

    /** Map drug_id → the open procurement ref covering it, if any. */
    protected function openProcurement(Store $store, array $drugIds): array
    {
        $open = [];

        PurchaseRequisitionItem::whereIn('drug_id', $drugIds)
            ->whereHas('requisition', fn ($q) => $q->where('store_id', $store->id)
                ->whereIn('status', self::OPEN_PRQ))
            ->with('requisition:id,requisition_number')
            ->get()
            ->each(function ($i) use (&$open) {
                $open[$i->drug_id] ??= [
                    'ref' => $i->requisition->requisition_number,
                    'url' => '/procurement/requisitions',
                ];
            });

        PurchaseOrderItem::whereIn('drug_id', $drugIds)
            ->whereRaw('received_qty + 0.0005 < quantity')
            ->whereHas('order', fn ($q) => $q->where('store_id', $store->id)
                ->whereIn('status', self::OPEN_PO))
            ->with('order:id,po_number')
            ->get()
            ->each(function ($i) use (&$open) {
                $open[$i->drug_id] ??= [
                    'ref' => $i->order->po_number,
                    'url' => '/procurement/orders/'.$i->order->id,
                ];
            });

        return $open;
    }
}
