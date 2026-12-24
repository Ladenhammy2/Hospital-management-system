<?php

namespace App\Services;

use App\Models\GlAccount;
use App\Support\TenantContext;

/** B12.5 — Financial statements engine: Trial Balance, Income Statement (P&L),
 *  Balance Sheet, and General Ledger account drilldowns.
 *  F-10: Derived entirely from posted journal lines. */
class FinancialStatementService
{
    public function __construct(private readonly GlService $glService) {}

    public function trialBalance(int $companyId, ?string $from = null, ?string $to = null, ?int $branchId = null): array
    {
        return $this->glService->trialBalance($companyId, $from, $to, $branchId);
    }

    public function accountLedger(int $accountId, ?string $from = null, ?string $to = null, ?int $branchId = null): ?array
    {
        $account = GlAccount::find($accountId);
        if (! $account) {
            return null;
        }

        return $this->glService->accountLedger($account, $from, $to, $branchId);
    }

    public function profitAndLoss(int $companyId, string $from, string $to, ?int $branchId = null): array
    {
        $tb = $this->glService->trialBalance($companyId, $from, $to, $branchId);

        $revenues = [];
        $totalRevenue = 0.0;

        $expenses = [];
        $totalExpense = 0.0;

        foreach ($tb['rows'] as $row) {
            if ($row['type'] === 'revenue') {
                // Revenue normal side is credit; net revenue is period_credit - period_debit
                $net = round((float) $row['period_credit'] - (float) $row['period_debit'], 2);
                $revenues[] = [
                    'id' => $row['id'],
                    'code' => $row['code'],
                    'name' => $row['name'],
                    'amount' => $net,
                ];
                $totalRevenue += $net;
            } elseif ($row['type'] === 'expense') {
                // Expense normal side is debit; net expense is period_debit - period_credit
                $net = round((float) $row['period_debit'] - (float) $row['period_credit'], 2);
                $expenses[] = [
                    'id' => $row['id'],
                    'code' => $row['code'],
                    'name' => $row['name'],
                    'amount' => $net,
                ];
                $totalExpense += $net;
            }
        }

        $netIncome = round($totalRevenue - $totalExpense, 2);

        return [
            'period' => ['from' => $from, 'to' => $to],
            'revenues' => $revenues,
            'total_revenue' => round($totalRevenue, 2),
            'expenses' => $expenses,
            'total_expense' => round($totalExpense, 2),
            'net_income' => $netIncome,
        ];
    }

    public function balanceSheet(int $companyId, string $asOf, ?int $branchId = null): array
    {
        // Cumulative Trial Balance up to $asOf
        $tb = $this->glService->trialBalance($companyId, null, $asOf, $branchId);

        $assets = [];
        $totalAssets = 0.0;

        $liabilities = [];
        $totalLiabilities = 0.0;

        $equities = [];
        $totalEquity = 0.0;

        $totalRevenue = 0.0;
        $totalExpense = 0.0;

        foreach ($tb['rows'] as $row) {
            $cl = (float) $row['closing_balance'];

            if ($row['type'] === 'asset') {
                $assets[] = [
                    'id' => $row['id'],
                    'code' => $row['code'],
                    'name' => $row['name'],
                    'amount' => $cl,
                ];
                $totalAssets += $cl;
            } elseif ($row['type'] === 'liability') {
                $liabilities[] = [
                    'id' => $row['id'],
                    'code' => $row['code'],
                    'name' => $row['name'],
                    'amount' => $cl,
                ];
                $totalLiabilities += $cl;
            } elseif ($row['type'] === 'equity') {
                $equities[] = [
                    'id' => $row['id'],
                    'code' => $row['code'],
                    'name' => $row['name'],
                    'amount' => $cl,
                ];
                $totalEquity += $cl;
            } elseif ($row['type'] === 'revenue') {
                $totalRevenue += $cl;
            } elseif ($row['type'] === 'expense') {
                $totalExpense += $cl;
            }
        }

        // Net profit/loss to date closes into equity
        $retainedEarnings = round($totalRevenue - $totalExpense, 2);
        $totalLiabilitiesAndEquity = round($totalLiabilities + $totalEquity + $retainedEarnings, 2);
        $isBalanced = abs($totalAssets - $totalLiabilitiesAndEquity) < 0.01;

        return [
            'as_of' => $asOf,
            'assets' => $assets,
            'total_assets' => round($totalAssets, 2),
            'liabilities' => $liabilities,
            'total_liabilities' => round($totalLiabilities, 2),
            'equity' => $equities,
            'retained_earnings_period' => $retainedEarnings,
            'total_equity' => round($totalEquity + $retainedEarnings, 2),
            'total_liabilities_and_equity' => $totalLiabilitiesAndEquity,
            'is_balanced' => $isBalanced,
            'difference' => round(abs($totalAssets - $totalLiabilitiesAndEquity), 2),
        ];
    }

    /**
     * Statement of Cash Flows: Operating, Investing, and Financing cash flows
     * reconciled with opening and closing cash & bank balances.
     */
    public function cashFlowStatement(int $companyId, string $from, string $to, ?int $branchId = null): array
    {
        $cashAccounts = GlAccount::query()
            ->where('company_id', $companyId)
            ->where('type', 'asset')
            ->where(function ($q) {
                $q->whereIn('code', ['1100', '1110'])
                    ->orWhere('code', 'LIKE', '11%');
            })
            ->pluck('id')
            ->all();

        // Calculate opening cash prior to $from
        $openingTotals = \App\Models\JournalLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->whereIn('journal_lines.gl_account_id', $cashAccounts)
            ->where('journal_entries.status', 'posted')
            ->where('journal_entries.entry_date', '<', $from)
            ->when($branchId, fn ($q) => $q->where('journal_entries.branch_id', $branchId))
            ->selectRaw('COALESCE(SUM(debit), 0) as dr, COALESCE(SUM(credit), 0) as cr')
            ->first();

        $openingCash = round((float) ($openingTotals->dr ?? 0) - (float) ($openingTotals->cr ?? 0), 2);

        // Find all journal entries in period that touch cash/bank accounts
        $cashEntries = \App\Models\JournalEntry::query()
            ->where('company_id', $companyId)
            ->where('status', 'posted')
            ->whereBetween('entry_date', [$from, $to])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->whereHas('lines', fn ($q) => $q->whereIn('gl_account_id', $cashAccounts))
            ->with(['lines.glAccount'])
            ->get();

        $operatingInflows = [
            'patient_collections' => 0.0,
            'claim_remittances' => 0.0,
            'patient_deposits' => 0.0,
            'other_receipts' => 0.0,
        ];

        $operatingOutflows = [
            'supplier_disbursements' => 0.0,
            'operating_expenses' => 0.0,
            'patient_refunds' => 0.0,
            'other_payments' => 0.0,
        ];

        $investingFlows = 0.0;
        $financingFlows = 0.0;

        foreach ($cashEntries as $entry) {
            $cashLines = $entry->lines->filter(fn ($l) => in_array($l->gl_account_id, $cashAccounts, true));
            $otherLines = $entry->lines->filter(fn ($l) => ! in_array($l->gl_account_id, $cashAccounts, true));

            $netCashDelta = (float) $cashLines->sum('debit') - (float) $cashLines->sum('credit');
            if (abs($netCashDelta) < 0.001) {
                continue;
            }

            if ($netCashDelta > 0) {
                // Inflow into cash/bank
                $hasAr = $otherLines->contains(fn ($l) => in_array($l->glAccount?->code, ['1120', '4100', '4200', '4300', '4400', '4500', '4600'], true));
                $hasIns = $otherLines->contains(fn ($l) => $l->glAccount?->code === '1130');
                $hasDep = $otherLines->contains(fn ($l) => $l->glAccount?->code === '2200');
                $hasCap = $otherLines->contains(fn ($l) => in_array($l->glAccount?->code, ['3100', '3200'], true));

                if ($hasCap) {
                    $financingFlows += $netCashDelta;
                } elseif ($hasIns) {
                    $operatingInflows['claim_remittances'] += $netCashDelta;
                } elseif ($hasDep) {
                    $operatingInflows['patient_deposits'] += $netCashDelta;
                } elseif ($hasAr) {
                    $operatingInflows['patient_collections'] += $netCashDelta;
                } else {
                    $operatingInflows['other_receipts'] += $netCashDelta;
                }
            } else {
                // Outflow from cash/bank
                $outflow = abs($netCashDelta);
                $hasAp = $otherLines->contains(fn ($l) => $l->glAccount?->code === '2100');
                $hasExp = $otherLines->contains(fn ($l) => $l->glAccount?->type === 'expense');
                $hasFix = $otherLines->contains(fn ($l) => in_array($l->glAccount?->code, ['1200', '1500'], true));
                $hasRef = $otherLines->contains(fn ($l) => in_array($l->glAccount?->code, ['1120', '2200'], true) && str_contains(strtolower($entry->memo), 'refund'));

                if ($hasFix) {
                    $investingFlows -= $outflow;
                } elseif ($hasAp) {
                    $operatingOutflows['supplier_disbursements'] += $outflow;
                } elseif ($hasRef) {
                    $operatingOutflows['patient_refunds'] += $outflow;
                } elseif ($hasExp) {
                    $operatingOutflows['operating_expenses'] += $outflow;
                } else {
                    $operatingOutflows['other_payments'] += $outflow;
                }
            }
        }

        $totInflows = array_sum($operatingInflows);
        $totOutflows = array_sum($operatingOutflows);
        $netOperating = round($totInflows - $totOutflows, 2);
        $netChange = round($netOperating + $investingFlows + $financingFlows, 2);
        $closingCash = round($openingCash + $netChange, 2);

        return [
            'period' => ['from' => $from, 'to' => $to],
            'operating' => [
                'inflows' => array_map(fn ($v) => round($v, 2), $operatingInflows),
                'total_inflows' => round($totInflows, 2),
                'outflows' => array_map(fn ($v) => round($v, 2), $operatingOutflows),
                'total_outflows' => round($totOutflows, 2),
                'net' => $netOperating,
            ],
            'investing' => [
                'net' => round($investingFlows, 2),
            ],
            'financing' => [
                'net' => round($financingFlows, 2),
            ],
            'net_change' => $netChange,
            'opening_cash' => $openingCash,
            'closing_cash' => $closingCash,
        ];
    }

    /**
     * Cost Center / Departmental financial performance report (Departmental P&L).
     */
    public function costCenterPerformance(int $companyId, string $from, string $to, ?int $branchId = null): array
    {
        $costCenters = \App\Models\CostCenter::query()
            ->where('active', true)
            ->orderBy('name')
            ->get(['id', 'code', 'name']);

        $lines = \App\Models\JournalLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('gl_accounts', 'gl_accounts.id', '=', 'journal_lines.gl_account_id')
            ->where('journal_entries.company_id', $companyId)
            ->where('journal_entries.status', 'posted')
            ->whereBetween('journal_entries.entry_date', [$from, $to])
            ->when($branchId, fn ($q) => $q->where('journal_entries.branch_id', $branchId))
            ->whereIn('gl_accounts.type', ['revenue', 'expense'])
            ->select([
                'journal_lines.cost_center_id',
                'gl_accounts.type as account_type',
                'journal_lines.debit',
                'journal_lines.credit',
            ])
            ->get();

        $rows = [];
        $totalRevenue = 0.0;
        $totalExpense = 0.0;

        foreach ($costCenters as $cc) {
            $ccLines = $lines->where('cost_center_id', $cc->id);
            $rev = $ccLines->where('account_type', 'revenue')->sum(fn ($l) => (float) $l->credit - (float) $l->debit);
            $exp = $ccLines->where('account_type', 'expense')->sum(fn ($l) => (float) $l->debit - (float) $l->credit);
            $rev = round(max(0, $rev), 2);
            $exp = round(max(0, $exp), 2);
            $margin = round($rev - $exp, 2);

            $totalRevenue += $rev;
            $totalExpense += $exp;

            $rows[] = [
                'id' => $cc->id,
                'code' => $cc->code,
                'name' => $cc->name,
                'revenue' => $rev,
                'expense' => $exp,
                'margin' => $margin,
                'margin_percent' => $rev > 0 ? round(($margin / $rev) * 100, 1) : 0,
            ];
        }

        // Unallocated / General lines
        $unallocated = $lines->whereNull('cost_center_id');
        $unallocRev = round(max(0, $unallocated->where('account_type', 'revenue')->sum(fn ($l) => (float) $l->credit - (float) $l->debit)), 2);
        $unallocExp = round(max(0, $unallocated->where('account_type', 'expense')->sum(fn ($l) => (float) $l->debit - (float) $l->credit)), 2);
        $unallocMargin = round($unallocRev - $unallocExp, 2);

        $totalRevenue += $unallocRev;
        $totalExpense += $unallocExp;

        $rows[] = [
            'id' => null,
            'code' => 'GEN',
            'name' => 'General / Unallocated Overheads',
            'revenue' => $unallocRev,
            'expense' => $unallocExp,
            'margin' => $unallocMargin,
            'margin_percent' => $unallocRev > 0 ? round(($unallocMargin / $unallocRev) * 100, 1) : 0,
        ];

        return [
            'period' => ['from' => $from, 'to' => $to],
            'rows' => $rows,
            'totals' => [
                'revenue' => round($totalRevenue, 2),
                'expense' => round($totalExpense, 2),
                'net_operating_income' => round($totalRevenue - $totalExpense, 2),
            ],
        ];
    }
}
