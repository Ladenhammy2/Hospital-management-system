<?php

namespace App\Services;

use App\Models\Drug;
use App\Models\PharmacyStockMovement;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** B10.13 — consumption reports: a fully derived rollup over the
 *  append-only stock ledger (I-1). No writes, no snapshots — the
 *  report re-derives on every read.
 *
 *  Semantics: exits split into CONSUMPTION (dispense / issue / usage —
 *  goods used as intended) versus LOSSES (expiry_writeoff /
 *  return_writeoff / supplier_return / NEGATIVE adjustment legs) so
 *  shrinkage is visible but never inflates usage. `transfer_out` is
 *  excluded — goods stay inside the organisation; counting them would
 *  double-count against the destination store's own consumption.
 *  Positive legs are out of scope (this is an outflow report).
 *
 *  Valuation: leg qty × the BATCH's unit_cost (the price paid at
 *  receipt — D-8 snapshot), falling back to the drug's cost_price for
 *  batch-less legs, 0 when neither exists.
 *
 *  Scoping: branch via global scopes; a store filter is restricted to
 *  the actor's assigned stores (I-9) — a foreign id is refused (S-7),
 *  never silently re-scoped. */
class ConsumptionReportService
{
    /** Exits that are consumption — goods used as intended. */
    public const CONSUMPTION_TYPES = ['dispense', 'issue', 'usage'];

    /** Exits that are losses — goods that left without being used. */
    public const LOSS_TYPES = ['expiry_writeoff', 'return_writeoff', 'supplier_return'];

    /** Exits reported as memo only — stock moved, not consumed. */
    public const MEMO_TYPES = ['transfer_out'];

    /** The widest window a single report may span. */
    public const MAX_DAYS = 366;

    public function __construct(
        protected PharmacyStockService $stock,
    ) {}

    /** Stores the actor may report on (I-9): own assigned, active. */
    public function storesFor(User $actor): Collection
    {
        return $actor->assignedStores()->where('active', true)
            ->orderBy('display_order')->orderBy('id')->get();
    }

    /** Validate the store filter against the actor's access. A foreign
     *  or unassigned id throws (S-7); null means "all my stores". */
    protected function resolveStore(User $actor, ?int $storeId): ?Store
    {
        if (! $storeId) {
            return null;
        }
        // Stores are company-scoped (no branch_id) — the company global
        // scope already hides foreign tenants; the explicit check is for
        // safety when a caller bypasses context.
        $store = Store::find($storeId);
        if (! $store || $store->company_id !== $actor->company_id) {
            throw ValidationException::withMessages(['store' => 'Unknown store.']);
        }
        if (! $store->hasAssignedUser($actor)) {
            throw ValidationException::withMessages([
                'store' => 'You are not assigned to this store (I-9).',
            ]);
        }

        return $store;
    }

    /** Clamp the window: from ≤ to ≤ MAX_DAYS. */
    public function range(?string $from, ?string $to): array
    {
        $from = $from ?: now()->startOfMonth()->toDateString();
        $to = $to ?: now()->toDateString();
        if ($from > $to) {
            throw ValidationException::withMessages(['from' => 'Start date must be on or before the end date.']);
        }
        if (\Carbon\Carbon::parse($from)->diffInDays(\Carbon\Carbon::parse($to)) > self::MAX_DAYS) {
            throw ValidationException::withMessages(['to' => 'The report window may not exceed '.self::MAX_DAYS.' days.']);
        }

        return [$from, $to];
    }

    /**
     * The full report payload.
     * @return array{stores: Collection, store_id: ?int, from: string, to: string,
     *               summary: array, byDrug: array, byStore: array, losses: array,
     *               transfers: array}
     */
    public function report(User $actor, ?int $storeId, string $from, string $to): array
    {
        $stores = $this->storesFor($actor);
        $store = $this->resolveStore($actor, $storeId);
        $storeIds = $store ? [$store->id] : $stores->pluck('id')->all();

        $legs = collect();
        if ($storeIds) {
            $legs = PharmacyStockMovement::whereIn('store_id', $storeIds)
                ->whereIn('type', [...self::CONSUMPTION_TYPES, ...self::LOSS_TYPES, 'adjustment', ...self::MEMO_TYPES])
                ->whereDate('created_at', '>=', $from)
                ->whereDate('created_at', '<=', $to)
                ->with([
                    'drug:id,name,strength,dosage_form_id,cost_price,is_consumable,controlled',
                    'drug.dosageForm:id,name',
                    'batch:id,unit_cost',
                    'createdBy:id,name',
                    'adjustmentReason:id,name',
                    'returnReason:id,name',
                ])
                ->orderBy('created_at')->get();
        }

        // Consumption vs losses vs memo — the report's core split.
        $consumption = $legs->filter(fn ($m) => in_array($m->type, self::CONSUMPTION_TYPES));
        $losses = $legs->filter(fn ($m) => in_array($m->type, self::LOSS_TYPES)
            || ($m->type === 'adjustment' && (float) $m->quantity < 0));
        $transfers = $legs->filter(fn ($m) => in_array($m->type, self::MEMO_TYPES));

        $byDrug = $legs->groupBy('drug_id')->map(function ($g, $drugId) {
            $drug = $g->first()->drug;
            $consumed = $g->filter(fn ($m) => in_array($m->type, self::CONSUMPTION_TYPES));
            $lost = $g->filter(fn ($m) => in_array($m->type, self::LOSS_TYPES)
                || ($m->type === 'adjustment' && (float) $m->quantity < 0));

            return [
                'drug_id' => (int) $drugId,
                'drug' => $drug?->label() ?? 'Unknown item',
                'consumable' => (bool) ($drug?->is_consumable),
                'controlled' => (bool) ($drug?->controlled),
                'dispense_qty' => $this->outQty($consumed->where('type', 'dispense')),
                'issue_qty' => $this->outQty($consumed->where('type', 'issue')),
                'usage_qty' => $this->outQty($consumed->where('type', 'usage')),
                'consumed_qty' => $this->outQty($consumed),
                'consumed_value' => $this->valueOf($consumed),
                'loss_qty' => $this->outQty($lost),
                'loss_value' => $this->valueOf($lost),
            ];
        })->filter(fn ($r) => $r['consumed_qty'] > 0 || $r['loss_qty'] > 0)
            ->sortByDesc('consumed_value')->values()->all();

        $byStore = $legs->groupBy('store_id')->map(function ($g, $sid) use ($stores) {
            $consumed = $g->filter(fn ($m) => in_array($m->type, self::CONSUMPTION_TYPES));
            $lost = $g->filter(fn ($m) => in_array($m->type, self::LOSS_TYPES)
                || ($m->type === 'adjustment' && (float) $m->quantity < 0));

            return [
                'store_id' => (int) $sid,
                'store' => $stores->firstWhere('id', $sid)?->name ?? "Store #{$sid}",
                'consumed_qty' => $this->outQty($consumed),
                'consumed_value' => $this->valueOf($consumed),
                'loss_qty' => $this->outQty($lost),
                'loss_value' => $this->valueOf($lost),
            ];
        })->sortBy('store')->values()->all();

        $lossesByType = $losses->groupBy('type')->map(fn ($g, $t) => [
            'type' => $t,
            'qty' => $this->outQty($g),
            'value' => $this->valueOf($g),
        ])->sortBy('type')->values()->all();

        return [
            'stores' => $stores->map(fn (Store $s) => ['id' => $s->id, 'name' => $s->name, 'code' => $s->code])->values(),
            'store_id' => $store?->id,
            'from' => $from,
            'to' => $to,
            'summary' => [
                'consumed_qty' => $this->outQty($consumption),
                'consumed_value' => $this->valueOf($consumption),
                'loss_qty' => $this->outQty($losses),
                'loss_value' => $this->valueOf($losses),
                'drugs' => count($byDrug),
            ],
            'byDrug' => $byDrug,
            'byStore' => $byStore,
            'losses' => $lossesByType,
            'transfers' => [
                'qty' => $this->outQty($transfers),
                'value' => $this->valueOf($transfers),
            ],
        ];
    }

    /** Leg-level drill for one drug+store window — batch, type, actor,
     *  source provenance (the ledger's deep-link labels). */
    public function detail(User $actor, int $storeId, int $drugId, string $from, string $to): Collection
    {
        $store = $this->resolveStore($actor, $storeId);
        $drug = Drug::findOrFail($drugId); // tenant-scoped — foreign 404s (S-7)

        $legs = PharmacyStockMovement::where('store_id', $store->id)
            ->where('drug_id', $drug->id)
            ->whereIn('type', [...self::CONSUMPTION_TYPES, ...self::LOSS_TYPES, 'adjustment', ...self::MEMO_TYPES])
            ->whereDate('created_at', '>=', $from)
            ->whereDate('created_at', '<=', $to)
            ->with(['batch:id,batch_no,unit_cost', 'createdBy:id,name',
                'adjustmentReason:id,name', 'returnReason:id,name'])
            ->orderByDesc('created_at')->get();

        $sources = $this->stock->sourceMap($legs);

        return $legs->map(fn (PharmacyStockMovement $m) => [
            'id' => $m->id,
            'at' => $m->created_at?->toDateTimeString(),
            'type' => $m->type,
            'quantity' => (float) $m->quantity,
            'value' => $this->legValue($m),
            'batch' => $m->batch?->batch_no,
            'reason' => $m->adjustmentReason?->name ?? $m->returnReason?->name,
            'actor' => $m->createdBy?->name,
            'note' => $m->note,
            'source' => $sources[$m->id] ?? null,
        ]);
    }

    /** Rows for the CSV export — the byDrug grid plus a totals line. */
    public function exportRows(array $report): array
    {
        $rows = [
            ['drug', 'consumable', 'controlled', 'dispensed_qty', 'issued_qty', 'usage_qty',
                'consumed_qty', 'consumed_value', 'loss_qty', 'loss_value'],
        ];
        foreach ($report['byDrug'] as $r) {
            $rows[] = [
                $r['drug'], $r['consumable'] ? 'yes' : 'no', $r['controlled'] ? 'yes' : 'no',
                $r['dispense_qty'], $r['issue_qty'], $r['usage_qty'],
                $r['consumed_qty'], $r['consumed_value'], $r['loss_qty'], $r['loss_value'],
            ];
        }
        $s = $report['summary'];
        $rows[] = [];
        $rows[] = ['TOTAL', '', '', '', '', '', $s['consumed_qty'], $s['consumed_value'], $s['loss_qty'], $s['loss_value']];

        return $rows;
    }

    // --------------------------------------------------------------
    // internals

    /** Signed outward legs carry negative quantity — report magnitudes. */
    protected function outQty(Collection $legs): float
    {
        return round(abs((float) $legs->where('quantity', '<', 0)->sum('quantity')), 3);
    }

    protected function valueOf(Collection $legs): float
    {
        return round($legs->sum(fn ($m) => $this->legValue($m)), 2);
    }

    /** Value of one leg: |qty| × batch cost, falling back to the drug's
     *  catalogue cost_price for batch-less legs (0 when neither). */
    protected function legValue(PharmacyStockMovement $m): float
    {
        $cost = $m->batch?->unit_cost !== null ? (float) $m->batch->unit_cost
            : ($m->drug?->cost_price !== null ? (float) $m->drug->cost_price : 0.0);

        return round(abs((float) $m->quantity) * $cost, 2);
    }
}
