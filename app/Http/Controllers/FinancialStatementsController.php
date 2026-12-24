<?php

namespace App\Http\Controllers;

use App\Models\GlAccount;
use App\Services\AuditLogger;
use App\Services\FinancialStatementService;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** B12.5 — Financial statements controller: Trial Balance, Income Statement (P&L),
 *  Balance Sheet, and General Ledger drilldowns. */
class FinancialStatementsController extends Controller
{
    public function __construct(private readonly FinancialStatementService $service) {}

    /** GET /finance/statements — view statements & ledger drilldowns. */
    public function index(Request $request): Response
    {
        $companyId = TenantContext::companyId() ?? Auth::user()->company_id;
        $branchId = TenantContext::branchId();

        $tab = $request->query('tab', 'trial_balance');
        $from = $request->query('from', now()->startOfYear()->toDateString());
        $to = $request->query('to', now()->toDateString());
        $accountId = $request->query('account_id');

        $data = [];

        if ($tab === 'trial_balance') {
            $data = $this->service->trialBalance($companyId, $from, $to, $branchId);
        } elseif ($tab === 'profit_loss') {
            $data = $this->service->profitAndLoss($companyId, $from, $to, $branchId);
        } elseif ($tab === 'balance_sheet') {
            $data = $this->service->balanceSheet($companyId, $to, $branchId);
        } elseif ($tab === 'cash_flow') {
            $data = $this->service->cashFlowStatement($companyId, $from, $to, $branchId);
        } elseif ($tab === 'cost_center') {
            $data = $this->service->costCenterPerformance($companyId, $from, $to, $branchId);
        } elseif ($tab === 'ledger') {
            if ($accountId) {
                $data = $this->service->accountLedger((int) $accountId, $from, $to, $branchId);
            }
        }

        $accounts = GlAccount::query()
            ->where('company_id', $companyId)
            ->where('active', true)
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'type'])
            ->map(fn ($a) => [
                'id' => $a->id,
                'label' => "{$a->code} - {$a->name} (".ucfirst($a->type).")",
            ]);

        AuditLogger::record('view', null,
            new: ['module' => 'finance', 'tab' => $tab, 'from' => $from, 'to' => $to],
            module: 'finance', pageKey: 'B12.5', reason: "Financial statement viewed: {$tab}"
        );

        return Inertia::render('Finance/Statements/Index', [
            'tab' => $tab,
            'filters' => [
                'from' => $from,
                'to' => $to,
                'account_id' => $accountId ? (int) $accountId : ($accounts[0]['id'] ?? null),
            ],
            'data' => $data,
            'accounts' => $accounts,
        ]);
    }

    /** GET /finance/statements-export — streamed CSV of active statement. */
    public function export(Request $request): StreamedResponse
    {
        $companyId = TenantContext::companyId() ?? Auth::user()->company_id;
        $branchId = TenantContext::branchId();

        $tab = $request->query('tab', 'trial_balance');
        $from = $request->query('from', now()->startOfYear()->toDateString());
        $to = $request->query('to', now()->toDateString());
        $accountId = $request->query('account_id');

        AuditLogger::record('export', null,
            new: ['module' => 'finance', 'tab' => $tab, 'from' => $from, 'to' => $to],
            module: 'finance', pageKey: 'B12.5', reason: "Financial statement CSV exported: {$tab}"
        );

        $filename = "financial_statement_{$tab}_{$to}.csv";

        return response()->streamDownload(function () use ($tab, $companyId, $from, $to, $branchId, $accountId) {
            $handle = fopen('php://output', 'w');

            if ($tab === 'trial_balance') {
                $tb = $this->service->trialBalance($companyId, $from, $to, $branchId);
                fputcsv($handle, ["TRIAL BALANCE ({$from} to {$to})"]);
                fputcsv($handle, ['Account Code', 'Account Name', 'Type', 'Opening Balance', 'Period Debit', 'Period Credit', 'Closing Debit', 'Closing Credit']);
                foreach ($tb['rows'] as $r) {
                    fputcsv($handle, [$r['code'], $r['name'], ucfirst($r['type']), $r['opening_balance'], $r['period_debit'], $r['period_credit'], $r['closing_debit'], $r['closing_credit']]);
                }
                fputcsv($handle, ['TOTALS', '', '', '', $tb['totals']['period_debit'], $tb['totals']['period_credit'], $tb['totals']['closing_debit'], $tb['totals']['closing_credit']]);
            } elseif ($tab === 'profit_loss') {
                $pl = $this->service->profitAndLoss($companyId, $from, $to, $branchId);
                fputcsv($handle, ["INCOME STATEMENT / PROFIT & LOSS ({$from} to {$to})"]);
                fputcsv($handle, ['--- REVENUE ---']);
                foreach ($pl['revenues'] as $r) {
                    fputcsv($handle, [$r['code'], $r['name'], $r['amount']]);
                }
                fputcsv($handle, ['TOTAL REVENUE', '', $pl['total_revenue']]);
                fputcsv($handle, []);
                fputcsv($handle, ['--- OPERATING EXPENSES ---']);
                foreach ($pl['expenses'] as $e) {
                    fputcsv($handle, [$e['code'], $e['name'], $e['amount']]);
                }
                fputcsv($handle, ['TOTAL EXPENSES', '', $pl['total_expense']]);
                fputcsv($handle, []);
                fputcsv($handle, ['NET INCOME / PROFIT', '', $pl['net_income']]);
            } elseif ($tab === 'balance_sheet') {
                $bs = $this->service->balanceSheet($companyId, $to, $branchId);
                fputcsv($handle, ["BALANCE SHEET (As of {$to})"]);
                fputcsv($handle, ['--- ASSETS ---']);
                foreach ($bs['assets'] as $a) {
                    fputcsv($handle, [$a['code'], $a['name'], $a['amount']]);
                }
                fputcsv($handle, ['TOTAL ASSETS', '', $bs['total_assets']]);
                fputcsv($handle, []);
                fputcsv($handle, ['--- LIABILITIES ---']);
                foreach ($bs['liabilities'] as $l) {
                    fputcsv($handle, [$l['code'], $l['name'], $l['amount']]);
                }
                fputcsv($handle, ['TOTAL LIABILITIES', '', $bs['total_liabilities']]);
                fputcsv($handle, []);
                fputcsv($handle, ['--- EQUITY ---']);
                foreach ($bs['equity'] as $eq) {
                    fputcsv($handle, [$eq['code'], $eq['name'], $eq['amount']]);
                }
                fputcsv($handle, ['Current Period Net Income', '', $bs['retained_earnings_period']]);
                fputcsv($handle, ['TOTAL EQUITY', '', $bs['total_equity']]);
                fputcsv($handle, []);
                fputcsv($handle, ['TOTAL LIABILITIES & EQUITY', '', $bs['total_liabilities_and_equity']]);
            } elseif ($tab === 'cash_flow') {
                $cf = $this->service->cashFlowStatement($companyId, $from, $to, $branchId);
                fputcsv($handle, ["STATEMENT OF CASH FLOWS ({$from} to {$to})"]);
                fputcsv($handle, ['--- CASH FLOWS FROM OPERATING ACTIVITIES ---']);
                fputcsv($handle, ['Patient Collections', $cf['operating']['inflows']['patient_collections']]);
                fputcsv($handle, ['Insurer / Sponsor Remittances', $cf['operating']['inflows']['claim_remittances']]);
                fputcsv($handle, ['Patient Deposits Received', $cf['operating']['inflows']['patient_deposits']]);
                fputcsv($handle, ['Other Operating Inflows', $cf['operating']['inflows']['other_receipts']]);
                fputcsv($handle, ['Total Operating Inflows', $cf['operating']['total_inflows']]);
                fputcsv($handle, []);
                fputcsv($handle, ['Supplier Disbursements', -$cf['operating']['outflows']['supplier_disbursements']]);
                fputcsv($handle, ['Operating Expenses & Petty Cash', -$cf['operating']['outflows']['operating_expenses']]);
                fputcsv($handle, ['Patient Refunds', -$cf['operating']['outflows']['patient_refunds']]);
                fputcsv($handle, ['Other Operating Outflows', -$cf['operating']['outflows']['other_payments']]);
                fputcsv($handle, ['Total Operating Outflows', -$cf['operating']['total_outflows']]);
                fputcsv($handle, ['Net Cash from Operating Activities', $cf['operating']['net']]);
                fputcsv($handle, []);
                fputcsv($handle, ['--- CASH FLOWS FROM INVESTING ACTIVITIES ---']);
                fputcsv($handle, ['Net Cash from Investing Activities', $cf['investing']['net']]);
                fputcsv($handle, []);
                fputcsv($handle, ['--- CASH FLOWS FROM FINANCING ACTIVITIES ---']);
                fputcsv($handle, ['Net Cash from Financing Activities', $cf['financing']['net']]);
                fputcsv($handle, []);
                fputcsv($handle, ['Net Increase / (Decrease) in Cash', $cf['net_change']]);
                fputcsv($handle, ['Cash & Bank at Beginning of Period', $cf['opening_cash']]);
                fputcsv($handle, ['Cash & Bank at End of Period', $cf['closing_cash']]);
            } elseif ($tab === 'cost_center') {
                $cc = $this->service->costCenterPerformance($companyId, $from, $to, $branchId);
                fputcsv($handle, ["COST CENTER & DEPARTMENTAL PERFORMANCE ({$from} to {$to})"]);
                fputcsv($handle, ['Cost Center Code', 'Department / Cost Center Name', 'Revenue', 'Expense', 'Contribution Margin', 'Margin %']);
                foreach ($cc['rows'] as $r) {
                    fputcsv($handle, [$r['code'], $r['name'], $r['revenue'], $r['expense'], $r['margin'], "{$r['margin_percent']}%"]);
                }
                fputcsv($handle, ['TOTALS', 'Organization Net Operating Income', $cc['totals']['revenue'], $cc['totals']['expense'], $cc['totals']['net_operating_income'], '']);
            } elseif ($tab === 'ledger' && $accountId) {
                $ledger = $this->service->accountLedger((int) $accountId, $from, $to, $branchId);
                if ($ledger) {
                    fputcsv($handle, ["ACCOUNT LEDGER: {$ledger['account']['code']} - {$ledger['account']['name']} ({$from} to {$to})"]);
                    fputcsv($handle, ['Opening Balance', '', '', '', '', $ledger['opening_balance']]);
                    fputcsv($handle, ['Date', 'Voucher #', 'Memo', 'Debit', 'Credit', 'Running Balance']);
                    foreach ($ledger['lines'] as $l) {
                        fputcsv($handle, [$l['entry_date'], $l['entry_number'], $l['memo'], $l['debit'], $l['credit'], $l['balance']]);
                    }
                    fputcsv($handle, ['Period Totals', '', '', $ledger['period_debit'], $ledger['period_credit'], $ledger['closing_balance']]);
                }
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
        ]);
    }
}
