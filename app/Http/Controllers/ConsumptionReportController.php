<?php

namespace App\Http\Controllers;

use App\Services\AuditLogger;
use App\Services\ConsumptionReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Response as FacadeResponse;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** B10.13 — consumption reports: a derived ledger rollup. Consumption
 *  (dispense/issue/usage) separated from losses (write-offs, supplier
 *  returns, negative adjustments); transfers memo'd, never counted.
 *  Store filter is the actor's assigned stores (I-9); view/export are
 *  audited like the billing reports (U-1). */
class ConsumptionReportController extends Controller
{
    public function index(Request $request, ConsumptionReportService $svc): Response|StreamedResponse
    {
        [$from, $to] = $svc->range($request->input('from'), $request->input('to'));
        $storeId = $request->integer('store_id') ?: null;
        $report = $svc->report($request->user(), $storeId, $from, $to);

        if ($request->boolean('export')) {
            AuditLogger::record('export', null, module: 'procurement', pageKey: 'B10.13',
                reason: "Consumption CSV exported for {$from}–{$to}", user: $request->user());

            return $this->csv("consumption-{$from}_to_{$to}.csv", $svc->exportRows($report));
        }

        // Optional drill — a drug + a single store opens the leg detail.
        $detail = null;
        if ($request->filled('drug_id') && $storeId) {
            $detail = $svc->detail($request->user(), $storeId, $request->integer('drug_id'), $from, $to)->all();
        }

        AuditLogger::record('view', null, module: 'procurement', pageKey: 'B10.13',
            reason: "Consumption viewed for {$from}–{$to}", user: $request->user());

        return Inertia::render('Reports/Consumption', [
            'filters' => ['from' => $from, 'to' => $to, 'store_id' => $storeId],
            'stores' => $report['stores'],
            'summary' => $report['summary'],
            'byDrug' => $report['byDrug'],
            'byStore' => $report['byStore'],
            'losses' => $report['losses'],
            'transfers' => $report['transfers'],
            'detail' => $detail,
            'detailDrugId' => $request->integer('drug_id') ?: null,
        ]);
    }

    /** The -export route lands here under B10.13.export. */
    public function export(Request $request, ConsumptionReportService $svc): StreamedResponse|Response
    {
        $request->merge(['export' => true]);

        return $this->index($request, $svc);
    }

    protected function csv(string $filename, array $rows): StreamedResponse
    {
        return FacadeResponse::streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            foreach ($rows as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }
}
