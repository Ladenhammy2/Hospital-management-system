<?php

namespace App\Services;

use App\Models\LabOrderItem;
use App\Models\LabReferral;
use App\Models\LabResult;
use App\Models\LabSample;

/** B14.6 — Lab workload & turnaround time. Items ordered in-window
 *  (`lab_orders.ordered_at`, branch-scoped) are the volume; TAT rides
 *  the pipeline chain: order → first covering sample's collected_at →
 *  received_at → first result's entered_at → validated_at. Amended
 *  results (version > 1) never move TAT — the v1 timestamps are the
 *  honest record (D-7). `lab_tests.turnaround_hours` is the SLA target
 *  — % within target is the headline KPI. Backlog aging is the only
 *  current-state section (unverified items as of NOW, not the window). */
class LabWorkloadReportService
{
    /** Stage boundaries, in order — each is (earlier → later) minutes. */
    private const STAGES = [
        'order→collected' => ['ordered_at', 'collected_at'],
        'collected→received' => ['collected_at', 'received_at'],
        'received→entered' => ['received_at', 'entered_at'],
        'entered→validated' => ['entered_at', 'validated_at'],
        'end-to-end' => ['ordered_at', 'validated_at'],
    ];

    private function percentile(array $sorted, float $p): ?float
    {
        if (empty($sorted)) {
            return null;
        }

        return $sorted[max(0, (int) ceil($p * count($sorted)) - 1)];
    }

    private function stats(array $minutes): array
    {
        $sorted = collect($minutes)->sort()->values()->all();

        return [
            'n' => count($sorted),
            'avg_h' => empty($sorted) ? null : round(array_sum($sorted) / count($sorted) / 60, 1),
            'median_h' => ($m = $this->percentile($sorted, 0.5)) !== null ? round($m / 60, 1) : null,
            'p90_h' => ($p = $this->percentile($sorted, 0.9)) !== null ? round($p / 60, 1) : null,
        ];
    }

    public function report(string $from, string $to): array
    {
        $bounds = [$from.' 00:00:00', $to.' 23:59:59'];

        // Items ordered in-window (non-cancelled orders + items).
        $items = LabOrderItem::query()
            ->join('lab_orders', 'lab_orders.id', '=', 'lab_order_items.lab_order_id')
            ->where('lab_orders.status', '!=', 'cancelled')
            ->whereNull('lab_orders.deleted_at')
            ->whereBetween('lab_orders.ordered_at', $bounds)
            ->with(['test:id,name,lab_section_id,turnaround_hours', 'test.section:id,name'])
            ->get([
                'lab_order_items.id', 'lab_order_items.lab_order_id', 'lab_order_items.lab_test_id',
                'lab_order_items.status', 'lab_orders.ordered_at', 'lab_orders.priority',
            ]);

        $itemIds = $items->pluck('id');

        // First covering sample per item — pivot through lab_sample_items.
        $samplesByItem = $itemIds->isEmpty() ? collect()
            : LabSample::query()
                ->join('lab_sample_items', 'lab_sample_items.lab_sample_id', '=', 'lab_samples.id')
                ->whereIn('lab_sample_items.lab_order_item_id', $itemIds)
                ->orderBy('lab_samples.collected_at')
                ->get([
                    'lab_sample_items.lab_order_item_id', 'lab_samples.collected_at',
                    'lab_samples.received_at', 'lab_samples.rejected_at',
                ])
                ->groupBy('lab_order_item_id')->map->first();

        // First result per item (v1 — amendments don't move TAT).
        $resultsByItem = $itemIds->isEmpty() ? collect()
            : LabResult::whereIn('lab_order_item_id', $itemIds)
                ->orderBy('version')->orderBy('entered_at')
                ->get(['lab_order_item_id', 'entered_at', 'validated_at'])
                ->groupBy('lab_order_item_id')->map->first();

        // Per-item timeline → staged durations (minutes).
        $stageMinutes = collect(self::STAGES)->map(fn () => collect());
        $e2eBySection = [];
        $e2eByTest = [];
        $e2eByPriority = [];

        foreach ($items as $item) {
            // ordered_at rides the join — raw string, not a cast attribute.
            $times = [
                'ordered_at' => \Carbon\Carbon::parse($item->ordered_at),
                'collected_at' => $samplesByItem->get($item->id)?->collected_at,
                'received_at' => $samplesByItem->get($item->id)?->received_at,
                'entered_at' => $resultsByItem->get($item->id)?->entered_at,
                'validated_at' => $resultsByItem->get($item->id)?->validated_at,
            ];
            foreach (self::STAGES as $stage => [$a, $b]) {
                if ($times[$a] && $times[$b]) {
                    // Carbon 3 diffs are signed — a stage can't go backwards;
                    // out-of-order timestamps are data anomalies, not TAT.
                    $mins = $times[$a]->diffInMinutes($times[$b]);
                    if ($mins < 0) {
                        continue;
                    }
                    $stageMinutes[$stage]->push($mins);
                    if ($stage === 'end-to-end') {
                        $e2eBySection[$item->test?->section?->name ?? 'Uncategorised'][] = $mins;
                        $key = $item->test?->name ?? 'Unknown test';
                        $e2eByTest[$key]['mins'][] = $mins;
                        $e2eByTest[$key]['target'] = $item->test?->turnaround_hours;
                        $e2eByPriority[$item->priority ?? 'routine'][] = $mins;
                    }
                }
            }
        }

        $volBySection = $items->groupBy(fn ($i) => $i->test?->section?->name ?? 'Uncategorised')->map->count();
        $volByTest = $items->groupBy(fn ($i) => $i->test?->name ?? 'Unknown test')->map->count();
        $volByPriority = $items->groupBy('priority')->map->count();

        $bySection = collect($volBySection)->map(fn ($count, $section) => [
            'section' => $section,
            'items' => $count,
            'avg_tat_h' => isset($e2eBySection[$section])
                ? round(array_sum($e2eBySection[$section]) / count($e2eBySection[$section]) / 60, 1) : null,
        ])->sortByDesc('items')->values()->all();

        $byTest = collect($volByTest)->map(function ($count, $test) use ($e2eByTest) {
            $mins = $e2eByTest[$test]['mins'] ?? [];
            $target = $e2eByTest[$test]['target'] ?? null;
            $met = $target ? collect($mins)->filter(fn ($m) => $m <= $target * 60)->count() : null;

            return [
                'test' => $test,
                'items' => $count,
                'avg_tat_h' => $mins ? round(array_sum($mins) / count($mins) / 60, 1) : null,
                'target_h' => $target,
                'pct_met' => $target && $mins ? round($met / count($mins) * 100, 1) : null,
            ];
        })->sortByDesc('items')->take(15)->values()->all();

        $byPriority = collect($volByPriority)->map(fn ($count, $p) => [
            'priority' => $p,
            'items' => $count,
            'avg_tat_h' => isset($e2eByPriority[$p])
                ? round(array_sum($e2eByPriority[$p]) / count($e2eByPriority[$p]) / 60, 1) : null,
        ])->sortByDesc('items')->values()->all();

        // Backlog aging — current state, not the window: items still
        // unverified on live orders, bucketed by how long they've waited.
        $backlog = LabOrderItem::query()
            ->join('lab_orders', 'lab_orders.id', '=', 'lab_order_items.lab_order_id')
            ->where('lab_orders.status', '!=', 'cancelled')
            ->whereNull('lab_orders.deleted_at')
            ->whereNotIn('lab_order_items.status', ['verified', 'cancelled'])
            ->get(['lab_orders.ordered_at']);
        $ageBuckets = ['0–2 h' => [0, 120], '2–6 h' => [120, 360], '6–24 h' => [360, 1440], '>24 h' => [1440, PHP_INT_MAX]];
        $backlogAging = collect($ageBuckets)->map(fn ($range, $label) => [
            'bucket' => $label,
            'items' => $backlog->filter(fn ($b) => ($m = \Carbon\Carbon::parse($b->ordered_at)->diffInMinutes(now())) >= $range[0] && $m < $range[1])->count(),
        ])->values()->all();

        // Rejections + send-outs — quality and outsource signals.
        $rejections = LabSample::whereNotNull('rejected_at')
            ->whereBetween('collected_at', $bounds)
            ->with('rejectionReason:id,name')
            ->get(['rejection_reason_id'])
            ->groupBy(fn ($s) => $s->rejectionReason?->name ?? 'Not recorded')
            ->map(fn ($g, $r) => ['reason' => $r, 'count' => $g->count()])
            ->sortByDesc('count')->values()->all();
        $collectedTotal = LabSample::whereBetween('collected_at', $bounds)->count();
        $rejectedTotal = LabSample::whereNotNull('rejected_at')->whereBetween('collected_at', $bounds)->count();

        $referrals = LabReferral::whereBetween('created_at', $bounds)->get(['status']);

        $stages = collect(self::STAGES)->keys()
            ->map(fn ($s) => ['stage' => $s] + $this->stats($stageMinutes[$s]->all()))
            ->values()->all();
        $e2e = collect($stageMinutes['end-to-end']);

        $e2eMinutes = fn ($i) => ($v = $resultsByItem->get($i->id)?->validated_at)
            ? \Carbon\Carbon::parse($i->ordered_at)->diffInMinutes($v) : null;
        $targets = $items->filter(fn ($i) =>
            ($m = $e2eMinutes($i)) !== null && $m >= 0 && $i->test?->turnaround_hours
        );
        $metCount = $targets->filter(fn ($i) => $e2eMinutes($i) <= $i->test->turnaround_hours * 60)->count();

        return [
            'summary' => [
                'items' => $items->count(),
                'completed' => $items->where('status', 'verified')->count(),
                'backlog_now' => $backlog->count(),
                'avg_e2e_h' => $e2e->isEmpty() ? null : round($e2e->avg() / 60, 1),
                'pct_on_target' => $targets->isEmpty() ? null : round($metCount / $targets->count() * 100, 1),
                'rejection_rate' => $collectedTotal ? round($rejectedTotal / $collectedTotal * 100, 1) : 0.0,
            ],
            'funnel' => $items->groupBy('status')->map(fn ($g, $s) => ['status' => $s, 'items' => $g->count()])
                ->sortByDesc('items')->values()->all(),
            'stages' => $stages,
            'bySection' => $bySection,
            'byTest' => $byTest,
            'byPriority' => $byPriority,
            'backlog' => $backlogAging,
            'rejections' => $rejections,
            'referrals' => [
                'sent' => $referrals->where('status', 'sent')->count(),   // still awaiting the outside lab
                'received' => $referrals->where('status', 'received')->count(),
                'cancelled' => $referrals->where('status', 'cancelled')->count(),
            ],
            'byDay' => $items->groupBy(fn ($i) => \Carbon\Carbon::parse($i->ordered_at)->toDateString())
                ->map(fn ($g, $d) => ['date' => $d, 'items' => $g->count()])
                ->sortBy('date')->values()->all(),
        ];
    }

    public function exportRows(array $r): array
    {
        $rows = [
            ['LAB WORKLOAD', 'items', 'completed', 'backlog', 'avg_e2e_h', 'pct_on_target', 'rejection_rate'],
            ['', $r['summary']['items'], $r['summary']['completed'], $r['summary']['backlog_now'],
                $r['summary']['avg_e2e_h'], $r['summary']['pct_on_target'], $r['summary']['rejection_rate']],
            [],
            ['TAT BY STAGE', 'stage', 'n', 'avg_h', 'median_h', 'p90_h'],
        ];
        foreach ($r['stages'] as $s) {
            $rows[] = ['', $s['stage'], $s['n'], $s['avg_h'], $s['median_h'], $s['p90_h']];
        }
        $rows[] = [];
        $rows[] = ['BY SECTION', 'section', 'items', 'avg_tat_h'];
        foreach ($r['bySection'] as $s) {
            $rows[] = ['', $s['section'], $s['items'], $s['avg_tat_h']];
        }
        $rows[] = [];
        $rows[] = ['BY TEST', 'test', 'items', 'avg_tat_h', 'target_h', 'pct_met'];
        foreach ($r['byTest'] as $t) {
            $rows[] = ['', $t['test'], $t['items'], $t['avg_tat_h'], $t['target_h'], $t['pct_met']];
        }
        $rows[] = [];
        $rows[] = ['BACKLOG AGING', 'bucket', 'items'];
        foreach ($r['backlog'] as $b) {
            $rows[] = ['', $b['bucket'], $b['items']];
        }
        $rows[] = [];
        $rows[] = ['REJECTIONS', 'reason', 'count'];
        foreach ($r['rejections'] as $x) {
            $rows[] = ['', $x['reason'], $x['count']];
        }
        $rows[] = [];
        $rows[] = ['BY DAY', 'date', 'items'];
        foreach ($r['byDay'] as $d) {
            $rows[] = ['', $d['date'], $d['items']];
        }

        return $rows;
    }
}
