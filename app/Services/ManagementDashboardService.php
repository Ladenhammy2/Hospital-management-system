<?php

namespace App\Services;

use App\Models\Encounter;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Collection;

/** B14.11 — Management dashboard: the oversight layer over the B14
 *  report suite. KPI tiles and trends are CONSUMED from the owning
 *  report services (never re-derived — a tile and its report must
 *  never disagree); only cross-module signals with no owning report
 *  get direct queries. Every panel links through to its report.
 *  The expiry panel keeps its own forward window (today → +90d) —
 *  it's a risk alert, not a period aggregate. */
class ManagementDashboardService
{
    public function __construct(
        private DailyOpdReportService $opd,
        private MorbidityReportService $morbidity,
        private RevenueReportService $revenue,
        private LabWorkloadReportService $lab,
        private ExpiryReportService $expiry,
    ) {}

    public function report(User $actor, string $from, string $to): array
    {
        $opd = $this->opd->report($from, $to);
        $rev = $this->revenue->report($from, $to);
        $lab = $this->lab->report($from, $to);
        $canCost = $actor->can('B8.6.edit');
        // Forward-looking horizon, independent of the window — the
        // expiry panel answers "what's at risk NOW".
        $exp = $this->expiry->report($actor, today()->toDateString(), today()->addDays(90)->toDateString(), $canCost);
        $cases = $this->morbidity->cases($from, $to);

        $backlogOver24 = collect($lab['backlog'])->firstWhere('bucket', '>24 h')['items'] ?? 0;
        $unsigned = Encounter::whereNull('ended_at')
            ->where('started_at', '<', now()->subDay())->count();
        $receivables = (float) Invoice::where('status', '!=', 'cancelled')
            ->selectRaw('COALESCE(SUM(total - paid_total), 0) as o')->value('o');

        return [
            'kpis' => [
                'attendances' => $opd['summary']['attendances'],
                'new' => $opd['summary']['new'],
                'revisit' => $opd['summary']['revisit'],
                'consults' => Encounter::whereBetween('started_at', [$from.' 00:00:00', $to.' 23:59:59'])->count(),
                'wait_avg_minutes' => $opd['summary']['wait_avg_minutes'] ?? null,
                'net_billed' => $rev['summary']['net'],
                'collected' => $rev['summary']['collected'],
                'lab_on_target' => $lab['summary']['pct_on_target'],
                'lab_avg_tat_h' => $lab['summary']['avg_e2e_h'],
                'receivables' => $receivables,
            ],
            'charts' => [
                'attendance' => $opd['byDay'],                 // {date,total,new,revisit,cancelled}
                'revenue' => $this->revenueSeries($rev['byDay'], $from, $to),
            ],
            'alerts' => [
                ['key' => 'notifiable', 'label' => 'Notifiable cases this period',
                    'count' => $cases->where('notifiable', true)->count(), 'href' => 'reports/notifiable-diseases'],
                ['key' => 'backlog', 'label' => 'Lab items waiting >24 h',
                    'count' => $backlogOver24, 'href' => 'reports/lab-workload'],
                ['key' => 'expiry', 'label' => 'Batches expired or ≤30 days',
                    'count' => $exp['summary']['expired']
                        + (collect($exp['matrix'])->firstWhere('bucket', '≤30 days')['batches'] ?? 0),
                    'value' => $exp['summary']['value_at_risk'], 'href' => 'reports/expiry'],
                ['key' => 'unsigned', 'label' => 'Encounters open >24 h',
                    'count' => $unsigned, 'href' => 'reports/doctor-performance'],
            ],
            'leaderboards' => [
                'doctors' => $this->topDoctors($from, $to),
                'diagnoses' => $cases->groupBy('diagnosis_code_id')
                    ->map(fn (Collection $g) => [
                        'code' => $g->first()->code?->code ?? '—',
                        'name' => $g->first()->code?->name ?? 'Unknown',
                        'cases' => $g->count(),
                    ])->sortByDesc('cases')->take(5)->values()->all(),
                'serviceLines' => array_slice($rev['byLine'], 0, 6),
            ],
        ];
    }

    /** Billed vs collected per day — billed comes from B14.5's
     *  series; collected rides payments.received_at (B9.9's lens). */
    private function revenueSeries(array $billedByDay, string $from, string $to): array
    {
        $collected = Payment::where('status', 'posted')
            ->whereBetween('received_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->selectRaw('DATE(received_at) as d, SUM(amount) as t')
            ->groupBy('d')->pluck('t', 'd');

        return collect($billedByDay)->mapWithKeys(fn ($r) => [$r['date'] => $r])
            ->union($collected->map(fn ($t, $d) => ['date' => $d, 'net' => 0.0])->all())
            ->sortKeys()
            ->map(fn ($r, $d) => [
                'date' => $d,
                'billed' => (float) ($r['net'] ?? 0),
                'collected' => (float) ($collected[$d] ?? 0),
            ])->values()->all();
    }

    private function topDoctors(string $from, string $to): array
    {
        return Encounter::query()
            ->join('doctor_profiles', 'doctor_profiles.id', '=', 'encounters.doctor_profile_id')
            ->whereBetween('encounters.started_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->selectRaw('doctor_profiles.name as doctor, COUNT(*) as consults')
            ->groupBy('doctor_profiles.id', 'doctor_profiles.name')
            ->orderByDesc('consults')->limit(5)
            ->get()->all();
    }
}
