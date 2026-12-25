<?php

namespace App\Services;

use App\Models\DrugPrice;
use App\Models\PharmacyBatch;
use App\Models\PharmacyStockMovement;
use App\Models\Store;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** B14.7 — Stock valuation: on-hand quantities and value per drug ×
 *  store, at cost and at sale price, as of a point in time. Unlike the
 *  windowed reports this is a SNAPSHOT — `as_of` (default today, future
 *  rejected) bounds the ledger: on-hand qty is SUM(movements.quantity)
 *  where created_at <= as_of end-of-day, so historical valuations
 *  reconstruct exactly (I-1 append-only). Cost basis is each batch's
 *  receipt unit_cost (I-8 gated, like B14.8); sale value resolves the
 *  GENERIC approved DrugPrice effective on as_of — patient-category
 *  rows are a billing concern, not stock value. I-9: the actor reports
 *  only on assigned stores. */
class StockValuationReportService
{
    private const DEAD_DAYS = 90;

    /** Stores the actor may report on (I-9): own assigned, active. */
    private function storesFor(User $actor): Collection
    {
        return $actor->assignedStores()->where('active', true)
            ->orderBy('name')->get(['stores.id', 'stores.name']);
    }

    /** S-7 — a store_id outside the actor's assignments is refused;
     *  null means "all my stores". */
    private function resolveStore(User $actor, ?int $storeId): ?Store
    {
        if (! $storeId) {
            return null;
        }
        $store = $this->storesFor($actor)->firstWhere('id', $storeId);
        if (! $store) {
            throw ValidationException::withMessages([
                'store' => 'You are not assigned to this store (I-9).',
            ]);
        }

        return $store;
    }

    /** Y-m-d, default today; a valuation date in the future is rejected
     *  (same rule as the DHIS2 month's future guard). */
    private function resolveAsOf(?string $asOf): string
    {
        if (! $asOf) {
            return today()->toDateString();
        }
        try {
            $date = Carbon::createFromFormat('Y-m-d', $asOf);
        } catch (\Throwable) {
            $date = null;
        }
        if (! $date) {
            throw ValidationException::withMessages(['as_of' => 'As-of date must be a valid date (Y-m-d).']);
        }
        if ($date->isFuture()) {
            throw ValidationException::withMessages(['as_of' => 'As-of date may not be in the future.']);
        }

        return $date->toDateString();
    }

    public function report(User $actor, ?string $asOf, bool $canCost, ?int $storeId = null): array
    {
        $asOf = $this->resolveAsOf($asOf);
        $asOfEnd = Carbon::parse($asOf)->endOfDay();
        $expiryHorizon = Carbon::parse($asOf)->addDays(90)->toDateString();
        $deadBefore = Carbon::parse($asOf)->subDays(self::DEAD_DAYS);

        $stores = $this->storesFor($actor);
        $store = $this->resolveStore($actor, $storeId);
        $storeIds = $store ? [$store->id] : $stores->pluck('id')->all();

        // Per-batch on-hand at as_of — the ledger is signed, so the sum
        // IS the balance; movements after as_of are excluded.
        $batches = PharmacyBatch::query()
            ->whereIn('store_id', $storeIds)
            ->when($store, fn ($q) => $q->where('store_id', $store->id))
            ->select('pharmacy_batches.*')
            ->selectSub(
                PharmacyStockMovement::whereColumn('pharmacy_batch_id', 'pharmacy_batches.id')
                    ->where('created_at', '<=', $asOfEnd)
                    ->selectRaw('COALESCE(SUM(quantity),0)'),
                'qty'
            )
            ->with(['drug:id,name,code,strength,dosage_form_id,reorder_level,controlled', 'store:id,name'])
            ->get()
            ->filter(fn ($b) => (float) $b->qty !== 0.0)
            ->values();

        // Last movement per drug×store for the dead-stock flag.
        $lastMoves = PharmacyStockMovement::query()
            ->whereIn('store_id', $storeIds)
            ->where('created_at', '<=', $asOfEnd)
            ->selectRaw('drug_id, store_id, MAX(created_at) AS last_at')
            ->groupBy('drug_id', 'store_id')
            ->get()
            ->keyBy(fn ($r) => $r->drug_id.'|'.$r->store_id);

        // Generic approved prices effective on as_of — latest row per
        // drug wins (ascending order + keyBy keeps the last).
        $drugIds = $batches->pluck('drug_id')->unique()->all();
        $salePrices = DrugPrice::query()
            ->whereIn('drug_id', $drugIds)
            ->whereNull('patient_category_id')
            ->where('status', 'approved')
            ->where('effective_from', '<=', $asOfEnd)
            ->orderBy('effective_from')->orderBy('id')
            ->get(['drug_id', 'price'])
            ->keyBy('drug_id');

        // Roll the batches up to drug × store lines.
        $lines = $batches->groupBy(fn ($b) => $b->drug_id.'|'.$b->store_id)
            ->map(function (Collection $group) use ($lastMoves, $salePrices, $expiryHorizon, $deadBefore, $asOf, $canCost) {
                $first = $group->first();
                $drugId = (int) $first->drug_id;
                $qty = (float) $group->sum('qty');
                $costedQty = (float) $group->whereNotNull('unit_cost')->sum('qty');
                $costValue = round($group->sum(fn ($b) => $b->unit_cost !== null ? (float) $b->qty * (float) $b->unit_cost : 0), 2);
                $avgCost = $costedQty > 0 ? round($costValue / $costedQty, 4) : null;
                $unpricedBatches = $group->whereNull('unit_cost')->count();
                $unpricedQty = (float) $group->whereNull('unit_cost')->sum('qty');
                // A batch driven below zero is a ledger anomaly even when
                // the drug×store total stays positive.
                $negative = $qty < 0 || $group->contains(fn ($b) => (float) $b->qty < 0);
                $salePrice = $salePrices->get($drugId)?->price;
                $salePrice = $salePrice !== null ? (float) $salePrice : null;
                $saleValue = $salePrice !== null ? round($qty * $salePrice, 2) : null;
                $expiringQty = (float) $group
                    ->filter(fn ($b) => $b->expires_at && $b->expires_at->toDateString() <= $expiryHorizon)
                    ->sum('qty');
                $lastAt = $lastMoves->get($drugId.'|'.$first->store_id)?->last_at;
                $reorderLevel = $first->drug?->reorder_level;

                return [
                    'store' => $first->store?->name ?? '—',
                    'drug' => $first->drug?->label() ?? '—',
                    'code' => $first->drug?->code,
                    'batches' => $group->count(),
                    'qty' => $qty,
                    'negative' => $negative,
                    'controlled' => (bool) ($first->drug?->controlled),
                    'below_reorder' => $reorderLevel !== null && $qty <= (float) $reorderLevel,
                    'reorder_level' => $reorderLevel !== null ? (float) $reorderLevel : null,
                    'expiring_90' => $expiringQty,
                    'last_movement_at' => $lastAt ? Carbon::parse($lastAt)->toDateString() : null,
                    'dead_stock' => $lastAt === null || Carbon::parse($lastAt)->lt($deadBefore),
                    'unpriced_batches' => $unpricedBatches,
                    'unpriced_qty' => $unpricedQty,
                    // I-8 — cost, sale and margin terms are cost-holder data.
                    'avg_unit_cost' => $canCost ? $avgCost : null,
                    'cost_value' => $canCost ? $costValue : null,
                    'sale_price' => $canCost ? $salePrice : null,
                    'sale_value' => $canCost ? $saleValue : null,
                    'margin' => $canCost && $saleValue !== null ? round($saleValue - $costValue, 2) : null,
                ];
            })
            ->sortByDesc(fn ($l) => $l['cost_value'] ?? $l['qty'])
            ->values();

        $byStore = $lines->groupBy('store')
            ->map(fn (Collection $g, $name) => [
                'store' => $name,
                'skus' => $g->count(),
                'units' => (float) $g->sum('qty'),
                'batches' => (int) $g->sum('batches'),
                'cost_value' => $canCost ? round((float) $g->sum('cost_value'), 2) : null,
                'sale_value' => $canCost ? round((float) $g->sum('sale_value'), 2) : null,
                'margin' => $canCost ? round((float) $g->sum('margin'), 2) : null,
            ])->sortBy('store')->values()->all();

        $costTotal = round((float) $lines->sum('cost_value'), 2);
        $saleTotal = round((float) $lines->sum('sale_value'), 2);
        $margin = round($saleTotal - $costTotal, 2);

        return [
            'as_of' => $asOf,
            'summary' => [
                'skus' => $lines->count(),
                'units' => (float) $lines->sum('qty'),
                'batches' => (int) $lines->sum('batches'),
                'cost_value' => $canCost ? $costTotal : null,
                'sale_value' => $canCost ? $saleTotal : null,
                'margin' => $canCost ? $margin : null,
                'margin_pct' => $canCost && $costTotal > 0 ? round($margin / $costTotal * 100, 1) : null,
                'below_reorder' => $lines->where('below_reorder', true)->count(),
                'dead_stock' => $lines->where('dead_stock', true)->count(),
                'unpriced_batches' => (int) $lines->sum('unpriced_batches'),
                'negative_lines' => $lines->where('negative', true)->count(),
            ],
            'byStore' => $byStore,
            'lines' => $lines->all(),
            'anomalies' => $lines->filter(fn ($l) => $l['negative'] || $l['unpriced_batches'] > 0)
                ->map(fn ($l) => [
                    'store' => $l['store'], 'drug' => $l['drug'],
                    'qty' => $l['qty'], 'negative' => $l['negative'],
                    'unpriced_batches' => $l['unpriced_batches'],
                    'unpriced_qty' => $l['unpriced_qty'],
                ])->values()->all(),
            'stores' => $stores->map(fn ($s) => ['value' => (string) $s->id, 'label' => $s->name])->all(),
        ];
    }

    public function exportRows(array $r, bool $canCost): array
    {
        $rows = [
            ['STOCK VALUATION', 'as_of', 'skus', 'units', 'cost_value', 'sale_value', 'margin', 'margin_pct',
                'below_reorder', 'dead_stock', 'unpriced_batches', 'negative_lines'],
            ['', $r['as_of'], $r['summary']['skus'], $r['summary']['units'],
                $r['summary']['cost_value'], $r['summary']['sale_value'], $r['summary']['margin'],
                $r['summary']['margin_pct'], $r['summary']['below_reorder'], $r['summary']['dead_stock'],
                $r['summary']['unpriced_batches'], $r['summary']['negative_lines']],
            [],
            ['BY STORE', 'store', 'skus', 'units', 'batches', 'cost_value', 'sale_value', 'margin'],
        ];
        foreach ($r['byStore'] as $s) {
            $rows[] = ['', $s['store'], $s['skus'], $s['units'], $s['batches'],
                $s['cost_value'], $s['sale_value'], $s['margin']];
        }
        $rows[] = [];
        $rows[] = ['LINES', 'store', 'drug', 'code', 'batches', 'qty', 'avg_unit_cost', 'cost_value',
            'sale_price', 'sale_value', 'margin', 'below_reorder', 'expiring_90', 'last_movement',
            'dead_stock', 'unpriced_batches'];
        foreach ($r['lines'] as $l) {
            $rows[] = ['', $l['store'], $l['drug'], $l['code'], $l['batches'], $l['qty'],
                $canCost ? $l['avg_unit_cost'] : '', $canCost ? $l['cost_value'] : '',
                $canCost ? $l['sale_price'] : '', $canCost ? $l['sale_value'] : '',
                $canCost ? $l['margin'] : '', $l['below_reorder'] ? 'yes' : '', $l['expiring_90'],
                $l['last_movement_at'] ?? '', $l['dead_stock'] ? 'yes' : '', $l['unpriced_batches']];
        }
        if ($r['anomalies'] !== []) {
            $rows[] = [];
            $rows[] = ['ANOMALIES', 'store', 'drug', 'qty', 'negative', 'unpriced_batches', 'unpriced_qty'];
            foreach ($r['anomalies'] as $a) {
                $rows[] = ['', $a['store'], $a['drug'], $a['qty'], $a['negative'] ? 'yes' : '',
                    $a['unpriced_batches'], $a['unpriced_qty']];
            }
        }

        return $rows;
    }
}
