<?php

namespace App\Http\Controllers;

use App\Services\ArApReportService;
use App\Services\AuditLogger;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** B12.2 — Receivables and Payables aging report.
 *  F-10: Derived ledger calculation of debtor and creditor positions. */
class ArApReportController extends Controller
{
    public function __construct(private readonly ArApReportService $service) {}

    /** GET /finance/ar-ap — AR and AP aging grids and summaries. */
    public function index(Request $request): Response
    {
        $companyId = TenantContext::companyId() ?? Auth::user()->company_id;
        $branchId = TenantContext::branchId();

        $asOf = $request->query('as_of', now()->toDateString());
        $report = $this->service->aging($companyId, $asOf, $branchId);

        AuditLogger::record('view', null,
            new: ['module' => 'finance', 'as_of' => $asOf],
            module: 'finance', pageKey: 'B12.2', reason: "AR/AP report viewed as of {$asOf}"
        );

        return Inertia::render('Finance/ArAp/Index', [
            'report' => $report,
            'filters' => [
                'as_of' => $asOf,
            ],
        ]);
    }

    /** GET /finance/ar-ap-export — streamed CSV of AR and AP schedules. */
    public function export(Request $request): StreamedResponse
    {
        $companyId = TenantContext::companyId() ?? Auth::user()->company_id;
        $branchId = TenantContext::branchId();

        $asOf = $request->query('as_of', now()->toDateString());
        $type = $request->query('type', 'all'); // 'all' | 'ar' | 'ap'

        $report = $this->service->aging($companyId, $asOf, $branchId);

        AuditLogger::record('export', null,
            new: ['module' => 'finance', 'as_of' => $asOf, 'type' => $type],
            module: 'finance', pageKey: 'B12.2', reason: "AR/AP aging CSV exported as of {$asOf}"
        );

        $filename = "ar_ap_aging_{$asOf}.csv";

        return response()->streamDownload(function () use ($report, $type) {
            $handle = fopen('php://output', 'w');

            if (in_array($type, ['all', 'ar'], true)) {
                fputcsv($handle, ['--- PATIENT ACCOUNTS RECEIVABLE ---']);
                fputcsv($handle, ['Invoice #', 'Patient Name', 'MRN', 'Invoice Date', 'Total', 'Paid', 'Due Balance', 'Age (Days)', 'Aging Bracket']);
                foreach ($report['patient_ar']['rows'] as $r) {
                    fputcsv($handle, [
                        $r['number'], $r['debtor'], $r['mrn'], $r['date'], $r['total'], $r['paid'], $r['due'], $r['age_days'], $r['bucket'],
                    ]);
                }

                fputcsv($handle, []);
                fputcsv($handle, ['--- INSURER / SPONSOR RECEIVABLE ---']);
                fputcsv($handle, ['Claim #', 'Insurer / Sponsor Name', 'Submission Date', 'Claimed', 'Remitted', 'Due Balance', 'Age (Days)', 'Aging Bracket']);
                foreach ($report['insurer_ar']['rows'] as $r) {
                    fputcsv($handle, [
                        $r['number'], $r['debtor'], $r['date'], $r['total'], $r['paid'], $r['due'], $r['age_days'], $r['bucket'],
                    ]);
                }
            }

            if (in_array($type, ['all', 'ap'], true)) {
                fputcsv($handle, []);
                fputcsv($handle, ['--- ACCOUNTS PAYABLE (SUPPLIERS) ---']);
                fputcsv($handle, ['Supplier Invoice #', 'Supplier Name', 'Invoice Date', 'Invoice Total', 'Paid Amount', 'Balance Due', 'Age (Days)', 'Aging Bracket']);
                foreach ($report['supplier_ap']['rows'] as $r) {
                    fputcsv($handle, [
                        $r['number'], $r['creditor'], $r['date'], $r['total'], $r['paid'], $r['due'], $r['age_days'], $r['bucket'],
                    ]);
                }
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
        ]);
    }
}
