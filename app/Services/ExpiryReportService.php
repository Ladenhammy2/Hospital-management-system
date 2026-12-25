<?php

namespace App\Services;

use App\Models\PharmacyBatch;
use App\Models\PharmacyStockMovement;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** B14.8 — Expiry & valuation: batches expired or nearing expiry with
 *  the value at risk. Forward-looking — the window is `expires_at`,
 *  not history: rows are (expires_at BETWEEN from AND to) OR already
 *  expired, on-hand qty derived from the pharmacy_stock_movements
 *  ledger (I-1). `unit_cost`, computed value, and `supplier` are I-8
 *  gated — the controller passes `canCost` (B8.6.edit) and every gated
 *  field is null-masked without it, in the page props AND the CSV. */
class ExpiryReportService
{
    private function bucket(int $daysLeft): string
    {
        return match (true) {
            $daysLeft < 0 => 'Expired',
            $daysLeft <= 30 => '≤30 days',
            $daysLeft <= 60 => '31–60 days',
            $daysLeft <= 90 => '61–90 days',
            default => '>90 days',
        };
    }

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

    public function report(User $actor, string $from, string $to, bool $canCost, ?int $storeId = null): array
    {
        $stores = $this->storesFor($actor);
        $store = $this->resolveStore($actor, $storeId);
        $storeIds = $store ? [$store->id] : $stores->pluck('id')->all();

        $batches = PharmacyBatch::query()
            ->whereIn('store_id', $storeIds)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $to)
            ->where(fn ($q) => $q->where('expires_at', '>=', $from)->orWhere('expires_at', '<', today()))
            ->when($store, fn ($q) => $q->where('store_id', $store->id))
            ->select('pharmacy_batches.*')
            ->selectSub(
                PharmacyStockMovement::whereColumn('pharmacy_batch_id', 'pharmacy_batches.id')
                    ->selectRaw('COALESCE(SUM(quantity),0)'),
                'qty'
            )
            ->with(['drug:id,name,strength,dosage_form_id', 'store:id,name', 'supplier:id,name'])
            ->get()
            ->filter(fn ($b) => (float) $b->qty > 0)
            ->sortBy('expires_at')
            ->values();

        $today = now()->startOfDay();
        $rows = $batches->map(function ($b) use ($today, $canCost) {
            $daysLeft = (int) $today->diffInDays($b->expires_at, false);
            $value = $b->unit_cost !== null ? round((float) $b->qty * (float) $b->unit_cost, 2) : null;

            return [
                'store' => $b->store?->name ?? '—',
                'drug' => $b->drug?->label() ?? '—',
                'batch_no' => $b->batch_no,
                'qty' => (float) $b->qty,
                'expires_at' => $b->expires_at->toDateString(),
                'days_left' => $daysLeft,
                'bucket' => $this->bucket($daysLeft),
                'expired' => $daysLeft < 0,
                'quarantined' => (bool) $b->quarantined,
                // I-8 — cost, value and supplier terms are cost-holder data.
                'unit_cost' => $canCost && $b->unit_cost !== null ? (float) $b->unit_cost : null,
                'value' => $canCost ? $value : null,
                'supplier' => $canCost ? ($b->supplier?->name) : null,
            ];
        });

        $bucketOrder = ['Expired', '≤30 days', '31–60 days', '61–90 days', '>90 days'];
        $matrix = $rows->groupBy('bucket')
            ->map(fn ($g, $bucket) => [
                'bucket' => $bucket,
                'batches' => $g->count(),
                'units' => (float) $g->sum('qty'),
                'value' => $canCost ? (float) $g->sum('value') : null,
            ])
            ->sortBy(fn ($r) => array_search($r['bucket'], $bucketOrder))->values()->all();

        $byDrug = $rows->groupBy('drug')
            ->map(fn ($g, $drug) => [
                'drug' => $drug,
                'batches' => $g->count(),
                'units' => (float) $g->sum('qty'),
                'value' => $canCost ? (float) $g->sum('value') : null,
            ])->sortByDesc(fn ($r) => $r['value'] ?? $r['units'])->take(20)->values()->all();

        return [
            'summary' => [
                'expired' => $rows->where('expired', true)->count(),
                'expiring' => $rows->where('expired', false)->count(),
                'units_at_risk' => (float) $rows->sum('qty'),
                'value_at_risk' => $canCost ? (float) $rows->sum('value') : null,
                'quarantined' => $rows->where('quarantined', true)->count(),
            ],
            'matrix' => $matrix,
            'byDrug' => $byDrug,
            'batches' => $rows->all(),
            'stores' => $stores->map(fn ($s) => ['value' => (string) $s->id, 'label' => $s->name])->all(),
        ];
    }

    public function exportRows(array $r, bool $canCost): array
    {
        $rows = [
            ['EXPIRY SUMMARY', 'expired', 'expiring', 'units_at_risk', 'value_at_risk', 'quarantined'],
            ['', $r['summary']['expired'], $r['summary']['expiring'], $r['summary']['units_at_risk'],
                $r['summary']['value_at_risk'], $r['summary']['quarantined']],
            [],
            ['BY BUCKET', 'bucket', 'batches', 'units', 'value'],
        ];
        foreach ($r['matrix'] as $m) {
            $rows[] = ['', $m['bucket'], $m['batches'], $m['units'], $canCost ? $m['value'] : ''];
        }
        $rows[] = [];
        $rows[] = ['BATCHES', 'store', 'drug', 'batch_no', 'qty', 'expires_at', 'days_left',
            'quarantined', 'unit_cost', 'value', 'supplier'];
        foreach ($r['batches'] as $b) {
            $rows[] = ['', $b['store'], $b['drug'], $b['batch_no'], $b['qty'], $b['expires_at'],
                $b['days_left'], $b['quarantined'] ? 'yes' : '', $canCost ? $b['unit_cost'] : '',
                $canCost ? $b['value'] : '', $canCost ? $b['supplier'] : ''];
        }

        return $rows;
    }
}
