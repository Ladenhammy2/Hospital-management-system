<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\StreamsCsv;
use App\Services\AuditLogger;
use App\Services\AuditReportService;
use App\Support\ReportRange;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** B14.12 — Audit consolidation: the aggregated reporting layer over
 *  the append-only `audit_entries` trail. Viewing and exporting the
 *  audit surface are themselves audited (U-6 spirit, B14 actions). */
class AuditReportsController extends Controller
{
    use StreamsCsv;

    public function index(Request $request, AuditReportService $svc): Response|StreamedResponse
    {
        [$from, $to] = ReportRange::resolve($request->input('from'), $request->input('to'));
        $report = $svc->report($from, $to);

        if ($request->boolean('export')) {
            AuditLogger::record('export', null, new: ['from' => $from, 'to' => $to],
                module: 'reporting', pageKey: 'B14.12',
                reason: "Audit report exported for {$from}–{$to}", user: $request->user());

            return $this->streamCsv("audit-report-{$from}_to_{$to}.csv", $svc->exportRows($report));
        }

        AuditLogger::record('view', null, module: 'reporting', pageKey: 'B14.12',
            reason: "Audit report viewed for {$from}–{$to}", user: $request->user());

        return Inertia::render('Reports/AuditReports', [
            'filters' => ['from' => $from, 'to' => $to],
            'report' => $report,
        ]);
    }

    /** The -export route lands here under B14.12.export. */
    public function export(Request $request, AuditReportService $svc): Response|StreamedResponse
    {
        $request->merge(['export' => true]);

        return $this->index($request, $svc);
    }
}
