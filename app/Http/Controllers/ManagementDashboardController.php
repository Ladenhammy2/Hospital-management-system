<?php

namespace App\Http\Controllers;

use App\Services\AuditLogger;
use App\Services\ManagementDashboardService;
use App\Support\ReportRange;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** B14.11 — Management dashboard: the oversight page at /statistics.
 *  View-only — the underlying reports own exporting. */
class ManagementDashboardController extends Controller
{
    public function index(Request $request, ManagementDashboardService $svc): Response
    {
        [$from, $to] = ReportRange::resolve($request->input('from'), $request->input('to'));
        $report = $svc->report($request->user(), $from, $to);

        AuditLogger::record('view', null, module: 'reporting', pageKey: 'B14.11',
            reason: "Management dashboard viewed for {$from}–{$to}", user: $request->user());

        return Inertia::render('Statistics', [
            'filters' => ['from' => $from, 'to' => $to],
            'report' => $report,
        ]);
    }
}
