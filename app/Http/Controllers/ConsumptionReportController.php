<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\StreamsCsv;
use App\Services\AuditLogger;
use App\Services\ConsumptionReportService;
use App\Services\ExpiryReportService;
use App\Services\StockValuationReportService;
use Illuminate\Http\Request;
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
    use StreamsCsv;

    public function index(Request $request, ConsumptionReportService $svc): Response|StreamedResponse
    {
        [$from, $to] = $svc->range($request->input('from'), $request->input('to'));
        $storeId = $request->integer('store_id') ?: null;
        $report = $svc->report($request->user(), $storeId, $from, $to);

        if ($request->boolean('export')) {
            AuditLogger::record('export', null, module: 'procurement', pageKey: 'B10.13',
                reason: "Consumption CSV exported for {$from}–{$to}", user: $request->user());

            return $this->streamCsv("consumption-{$from}_to_{$to}.csv", $svc->exportRows($report));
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

    /** B14.8 — expiry & valuation: forward-looking — `from`/`to` are the
     *  EXPIRY window (default today → +90d, matching B8.7's horizon),
     *  not a history range. I-8: cost/value/supplier columns are
     *  null-masked unless the actor holds B8.6.edit — in the props and
     *  inside the CSV rows alike. */
    public function expiry(Request $request, ExpiryReportService $svc): Response|StreamedResponse
    {
        $from = $request->date('from')?->toDateString() ?? today()->toDateString();
        $to = $request->date('to')?->toDateString() ?? today()->addDays(90)->toDateString();
        $storeId = $request->integer('store_id') ?: null;
        $canCost = $request->user()->can('B8.6.edit');
        $report = $svc->report($request->user(), $from, $to, $canCost, $storeId);

        if ($request->boolean('export')) {
            AuditLogger::record('export', null, module: 'reporting', pageKey: 'B14.8',
                reason: "Expiry report exported (expires ≤ {$to})", user: $request->user());

            return $this->streamCsv("expiry-{$from}_to_{$to}.csv", $svc->exportRows($report, $canCost));
        }

        AuditLogger::record('view', null, module: 'reporting', pageKey: 'B14.8',
            reason: "Expiry report viewed (expires ≤ {$to})", user: $request->user());

        return Inertia::render('Reports/Expiry', [
            'filters' => ['from' => $from, 'to' => $to, 'store_id' => $storeId],
            'report' => $report,
            'canCost' => $canCost,
        ]);
    }

    /** The -export route lands here under B14.8.export. */
    public function expiryExport(Request $request, ExpiryReportService $svc): Response|StreamedResponse
    {
        $request->merge(['export' => true]);

        return $this->expiry($request, $svc);
    }

    /** B14.7 — stock valuation: a SNAPSHOT, not a window — `as_of`
     *  (default today, future rejected by the service) bounds the
     *  ledger. I-8: cost/sale/margin columns are null-masked unless the
     *  actor holds B8.6.edit — in the props and inside the CSV alike. */
    public function stockValuation(Request $request, StockValuationReportService $svc): Response|StreamedResponse
    {
        $storeId = $request->integer('store_id') ?: null;
        $canCost = $request->user()->can('B8.6.edit');
        $report = $svc->report($request->user(), $request->input('as_of'), $canCost, $storeId);
        $asOf = $report['as_of'];

        if ($request->boolean('export')) {
            AuditLogger::record('export', null, module: 'reporting', pageKey: 'B14.7',
                reason: "Stock valuation exported as of {$asOf}", user: $request->user());

            return $this->streamCsv("stock-valuation-{$asOf}.csv", $svc->exportRows($report, $canCost));
        }

        AuditLogger::record('view', null, module: 'reporting', pageKey: 'B14.7',
            reason: "Stock valuation viewed as of {$asOf}", user: $request->user());

        return Inertia::render('Reports/StockValuation', [
            'filters' => ['as_of' => $asOf, 'store_id' => $storeId],
            'report' => $report,
            'canCost' => $canCost,
        ]);
    }

    /** The -export route lands here under B14.7.export. */
    public function stockValuationExport(Request $request, StockValuationReportService $svc): Response|StreamedResponse
    {
        $request->merge(['export' => true]);

        return $this->stockValuation($request, $svc);
    }
}
