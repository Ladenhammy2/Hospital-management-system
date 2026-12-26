<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\StreamsCsv;
use App\Services\AuditLogger;
use App\Services\DailyOpdReportService;
use App\Services\DemographicsReportService;
use App\Services\Dhis2ExportService;
use App\Services\DoctorPerformanceReportService;
use App\Services\LabWorkloadReportService;
use App\Services\MorbidityReportService;
use App\Services\NotifiableReportService;
use App\Support\ReportRange;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** B14.1 / B14.3 — the clinical reports. Both are derived reads (F-10);
 *  the -export routes land in the same method under the page's export
 *  cap (StreamsCsv). Views and exports audited (U-1). */
class ClinicalReportsController extends Controller
{
    use StreamsCsv;

    /** B14.1 — Daily OPD statistics: attendances split new/revisit,
     *  by type/status/day/referral/doctor, plus the age×sex MoH grid. */
    public function dailyOpd(Request $request, DailyOpdReportService $svc): Response|StreamedResponse
    {
        [$from, $to] = ReportRange::resolve($request->input('from'), $request->input('to'));
        $report = $svc->report($from, $to);

        if ($request->boolean('export')) {
            AuditLogger::record('export', null, module: 'reporting', pageKey: 'B14.1',
                reason: "Daily OPD statistics exported for {$from}–{$to}", user: $request->user());

            return $this->streamCsv("daily-opd-{$from}_to_{$to}.csv", $svc->exportRows($report));
        }

        AuditLogger::record('view', null, module: 'reporting', pageKey: 'B14.1',
            reason: "Daily OPD statistics viewed for {$from}–{$to}", user: $request->user());

        return Inertia::render('Reports/DailyOpd', [
            'filters' => ['from' => $from, 'to' => $to],
            'report' => $report,
        ]);
    }

    /** The -export route lands here under B14.1.export. */
    public function dailyOpdExport(Request $request, DailyOpdReportService $svc): Response|StreamedResponse
    {
        $request->merge(['export' => true]);

        return $this->dailyOpd($request, $svc);
    }

    /** B14.3 — Demographic reports: registrations in the window plus the
     *  registered-base census at the window end. */
    public function demographics(Request $request, DemographicsReportService $svc): Response|StreamedResponse
    {
        [$from, $to] = ReportRange::resolve($request->input('from'), $request->input('to'));
        $report = $svc->report($from, $to);

        if ($request->boolean('export')) {
            AuditLogger::record('export', null, module: 'reporting', pageKey: 'B14.3',
                reason: "Demographic report exported for {$from}–{$to}", user: $request->user());

            return $this->streamCsv("demographics-{$from}_to_{$to}.csv", $svc->exportRows($report));
        }

        AuditLogger::record('view', null, module: 'reporting', pageKey: 'B14.3',
            reason: "Demographic report viewed for {$from}–{$to}", user: $request->user());

        return Inertia::render('Reports/Demographics', [
            'filters' => ['from' => $from, 'to' => $to],
            'report' => $report,
        ]);
    }

    /** The -export route lands here under B14.3.export. */
    public function demographicsExport(Request $request, DemographicsReportService $svc): Response|StreamedResponse
    {
        $request->merge(['export' => true]);

        return $this->demographics($request, $svc);
    }

    /** B14.2 — Morbidity: the disease × age-band MoH return. */
    public function morbidity(Request $request, MorbidityReportService $svc): Response|StreamedResponse
    {
        [$from, $to] = ReportRange::resolve($request->input('from'), $request->input('to'));
        $report = $svc->report($from, $to);

        if ($request->boolean('export')) {
            AuditLogger::record('export', null, module: 'reporting', pageKey: 'B14.2',
                reason: "Morbidity report exported for {$from}–{$to}", user: $request->user());

            return $this->streamCsv("morbidity-{$from}_to_{$to}.csv", $svc->exportRows($report));
        }

        AuditLogger::record('view', null, module: 'reporting', pageKey: 'B14.2',
            reason: "Morbidity report viewed for {$from}–{$to}", user: $request->user());

        return Inertia::render('Reports/Morbidity', [
            'filters' => ['from' => $from, 'to' => $to],
            'report' => $report,
        ]);
    }

    /** The -export route lands here under B14.2.export. */
    public function morbidityExport(Request $request, MorbidityReportService $svc): Response|StreamedResponse
    {
        $request->merge(['export' => true]);

        return $this->morbidity($request, $svc);
    }

    /** B14.9 — Notifiable disease surveillance: weekly aggregation plus
     *  the statutory case line list. */
    public function notifiable(Request $request, NotifiableReportService $svc): Response|StreamedResponse
    {
        [$from, $to] = ReportRange::resolve($request->input('from'), $request->input('to'));
        $report = $svc->report($from, $to);

        if ($request->boolean('export')) {
            AuditLogger::record('export', null, module: 'reporting', pageKey: 'B14.9',
                reason: "Notifiable disease report exported for {$from}–{$to}", user: $request->user());

            return $this->streamCsv("notifiable-{$from}_to_{$to}.csv", $svc->exportRows($report));
        }

        AuditLogger::record('view', null, module: 'reporting', pageKey: 'B14.9',
            reason: "Notifiable disease report viewed for {$from}–{$to}", user: $request->user());

        return Inertia::render('Reports/Notifiable', [
            'filters' => ['from' => $from, 'to' => $to],
            'report' => $report,
        ]);
    }

    /** The -export route lands here under B14.9.export. */
    public function notifiableExport(Request $request, NotifiableReportService $svc): Response|StreamedResponse
    {
        $request->merge(['export' => true]);

        return $this->notifiable($request, $svc);
    }

    /** B14.4 — Doctor performance: volume, duration, wait, reliability,
     *  and ordering intensity per clinician. */
    public function doctorPerformance(Request $request, DoctorPerformanceReportService $svc): Response|StreamedResponse
    {
        [$from, $to] = ReportRange::resolve($request->input('from'), $request->input('to'));
        $doctorId = $request->integer('doctor_profile_id') ?: null;
        $report = $svc->report($from, $to, $doctorId);

        if ($request->boolean('export')) {
            AuditLogger::record('export', null, module: 'reporting', pageKey: 'B14.4',
                reason: "Doctor performance report exported for {$from}–{$to}", user: $request->user());

            return $this->streamCsv("doctor-performance-{$from}_to_{$to}.csv", $svc->exportRows($report));
        }

        AuditLogger::record('view', null, module: 'reporting', pageKey: 'B14.4',
            reason: "Doctor performance report viewed for {$from}–{$to}", user: $request->user());

        return Inertia::render('Reports/DoctorPerformance', [
            'filters' => ['from' => $from, 'to' => $to, 'doctor_profile_id' => $doctorId],
            'report' => $report,
        ]);
    }

    /** The -export route lands here under B14.4.export. */
    public function doctorPerformanceExport(Request $request, DoctorPerformanceReportService $svc): Response|StreamedResponse
    {
        $request->merge(['export' => true]);

        return $this->doctorPerformance($request, $svc);
    }

    /** B14.6 — Lab workload & TAT: pipeline funnel, staged and
     *  end-to-end turnaround, % within target, backlog aging. */
    public function labWorkload(Request $request, LabWorkloadReportService $svc): Response|StreamedResponse
    {
        [$from, $to] = ReportRange::resolve($request->input('from'), $request->input('to'));
        $report = $svc->report($from, $to);

        if ($request->boolean('export')) {
            AuditLogger::record('export', null, module: 'reporting', pageKey: 'B14.6',
                reason: "Lab workload report exported for {$from}–{$to}", user: $request->user());

            return $this->streamCsv("lab-workload-{$from}_to_{$to}.csv", $svc->exportRows($report));
        }

        AuditLogger::record('view', null, module: 'reporting', pageKey: 'B14.6',
            reason: "Lab workload report viewed for {$from}–{$to}", user: $request->user());

        return Inertia::render('Reports/LabWorkload', [
            'filters' => ['from' => $from, 'to' => $to],
            'report' => $report,
        ]);
    }

    /** The -export route lands here under B14.6.export. */
    public function labWorkloadExport(Request $request, LabWorkloadReportService $svc): Response|StreamedResponse
    {
        $request->merge(['export' => true]);

        return $this->labWorkload($request, $svc);
    }

    /** B14.10 — MoH / DHIS2: the monthly aggregate dataValueSet.
     *  Driven by `month` (Y-m), not a from/to range; `format` = csv|json. */
    public function dhis2(Request $request, Dhis2ExportService $svc): Response|StreamedResponse|JsonResponse
    {
        $month = $request->input('month') ?: now()->subMonth()->format('Y-m');
        $dataset = $svc->dataset($month);

        if ($request->boolean('export')) {
            $format = $request->input('format') === 'json' ? 'json' : 'csv';
            AuditLogger::record('export', null, new: ['month' => $dataset['month'], 'format' => $format],
                module: 'reporting', pageKey: 'B14.10',
                reason: "MoH/DHIS2 {$format} export for {$dataset['period']}", user: $request->user());
            if ($format === 'json') {
                return response()->json($svc->payload($dataset), 200,
                    ['Content-Disposition' => 'attachment; filename="dhis2-'.$dataset['period'].'.json"']);
            }

            return $this->streamCsv("dhis2-{$dataset['period']}.csv", $svc->csvRows($dataset, $request->user()));
        }

        AuditLogger::record('view', null, module: 'reporting', pageKey: 'B14.10',
            reason: "MoH/DHIS2 export previewed for {$dataset['month']}", user: $request->user());

        // V-13 — outbound config (token stays write-only) + the push
        // trail for this company.
        $outbound = \App\Services\Dhis2PushService::config($request->user()->company_id);
        $pushes = \App\Models\Dhis2Push::orderByDesc('id')->limit(10)->get()
            ->map(fn ($p) => [
                'id' => $p->id, 'period' => $p->period, 'status' => $p->status,
                'datavalues' => $p->datavalues, 'error' => $p->error,
                'pushed_by' => $p->pushedBy?->name,
                'pushed_at' => $p->pushed_at?->toDateTimeString(),
            ])->all();

        return Inertia::render('Reports/Dhis2', [
            'filters' => ['month' => $dataset['month']],
            'dataset' => $dataset,
            'outbound' => [
                'enabled' => $outbound['enabled'],
                'endpoint_url' => $outbound['endpoint_url'],
                'api_token_set' => $outbound['api_token'] !== '',
            ],
            'pushes' => $pushes,
        ]);
    }

    /** The -export route lands here under B14.10.export. */
    public function dhis2Export(Request $request, Dhis2ExportService $svc): Response|StreamedResponse|JsonResponse
    {
        $request->merge(['export' => true]);

        return $this->dhis2($request, $svc);
    }
}
