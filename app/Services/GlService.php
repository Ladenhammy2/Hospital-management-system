<?php

namespace App\Services;

use App\Models\FiscalPeriod;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\NumberSequence;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * B12.1 — General Ledger core engine.
 *
 * Enforces:
 * - F-1: Posted vouchers are immutable. Corrections post through reverse().
 * - F-7: Locked or closed fiscal periods refuse postings.
 * - F-8: Currency, exchange rate, and base values recorded.
 * - F-9: Gap-aware atomic sequence (JE-*).
 * - V-9: Balance invariant (Σ debit == Σ credit) checked before DB write.
 */
class GlService
{
    /**
     * Post or draft a double-entry journal voucher.
     *
     * @param  array{
     *     entry_date: string,
     *     memo: string,
     *     status?: string,
     *     branch_id?: ?int,
     *     currency?: string,
     *     exchange_rate?: float,
     *     source?: ?Model,
     *     lines: array<int, array{
     *         gl_account_id: int,
     *         cost_center_id?: ?int,
     *         debit?: float|int|string,
     *         credit?: float|int|string,
     *         memo?: ?string
     *     }>
     * }  $payload
     */
    public function post(array $payload, User $actor, bool $isDraft = false): JournalEntry
    {
        $companyId = TenantContext::companyId() ?? $actor->company_id;
        $branchId = $payload['branch_id'] ?? TenantContext::branchId() ?? $actor->branch_id;

        $entryDate = Carbon::parse($payload['entry_date'] ?? now())->toDateString();
        $memo = trim((string) ($payload['memo'] ?? ''));
        if ($memo === '') {
            throw ValidationException::withMessages(['memo' => 'A memo is required for journal entries.']);
        }

        // F-7: Verify fiscal period is open
        $period = FiscalPeriod::query()
            ->where('company_id', $companyId)
            ->where('starts_at', '<=', $entryDate)
            ->where('ends_at', '>=', $entryDate)
            ->first();

        if (! $period) {
            $year = Carbon::parse($entryDate)->year;
            $period = FiscalPeriod::create([
                'company_id' => $companyId,
                'code' => "FY{$year}",
                'name' => "Fiscal Year {$year}",
                'starts_at' => "{$year}-01-01",
                'ends_at' => "{$year}-12-31",
                'status' => 'open',
                'active' => true,
            ]);
        }

        if ($period->isClosed()) {
            throw ValidationException::withMessages([
                'entry_date' => "Fiscal period for {$entryDate} is closed (F-7).",
            ]);
        }

        $lines = $payload['lines'] ?? [];
        if (count($lines) < 2) {
            throw ValidationException::withMessages([
                'lines' => 'A journal entry requires at least two lines.',
            ]);
        }

        // Validate and sanitize lines
        $totalDebit = 0.0;
        $totalCredit = 0.0;
        $sanitizedLines = [];

        $accountIds = collect($lines)->pluck('gl_account_id')->unique()->all();
        $validAccounts = GlAccount::query()
            ->where('company_id', $companyId)
            ->where('active', true)
            ->whereIn('id', $accountIds)
            ->pluck('id')
            ->all();

        foreach ($lines as $idx => $line) {
            $accId = (int) ($line['gl_account_id'] ?? 0);
            if (! in_array($accId, $validAccounts, true)) {
                throw ValidationException::withMessages([
                    "lines.{$idx}.gl_account_id" => 'Invalid or inactive GL account for this company (S-7).',
                ]);
            }

            $dr = round((float) ($line['debit'] ?? 0), 4);
            $cr = round((float) ($line['credit'] ?? 0), 4);

            if ($dr < 0 || $cr < 0) {
                throw ValidationException::withMessages([
                    "lines.{$idx}" => 'Negative amounts are not allowed on journal lines.',
                ]);
            }

            if ($dr > 0 && $cr > 0) {
                throw ValidationException::withMessages([
                    "lines.{$idx}" => 'A line cannot have both a debit and a credit.',
                ]);
            }

            if ($dr === 0.0 && $cr === 0.0) {
                continue; // Skip zero lines if any
            }

            $totalDebit += $dr;
            $totalCredit += $cr;

            $sanitizedLines[] = [
                'gl_account_id' => $accId,
                'cost_center_id' => ! empty($line['cost_center_id']) ? (int) $line['cost_center_id'] : null,
                'debit' => $dr,
                'credit' => $cr,
                'memo' => ! empty($line['memo']) ? trim((string) $line['memo']) : null,
                'display_order' => $idx + 1,
            ];
        }

        if (count($sanitizedLines) < 2) {
            throw ValidationException::withMessages([
                'lines' => 'At least two non-zero lines are required.',
            ]);
        }

        // V-9 balance check
        if (abs($totalDebit - $totalCredit) > 0.0001) {
            throw ValidationException::withMessages([
                'lines' => sprintf('Journal does not balance: Debits (%.2f) != Credits (%.2f).', $totalDebit, $totalCredit),
            ]);
        }

        $source = $payload['source'] ?? null;

        return DB::transaction(function () use (
            $companyId, $branchId, $entryDate, $period, $memo, $isDraft,
            $sanitizedLines, $actor, $payload, $source, $totalDebit
        ) {
            $number = NumberSequence::next($companyId, 'JE', ['prefix' => 'JE-', 'pad_length' => 6]);
            $status = $isDraft ? 'draft' : 'posted';

            $entry = JournalEntry::create([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'entry_number' => $number,
                'entry_date' => $entryDate,
                'fiscal_period_id' => $period->id,
                'memo' => $memo,
                'status' => $status,
                'source_type' => $source ? $source::class : null,
                'source_id' => $source?->getKey(),
                'currency' => $payload['currency'] ?? config('clinic.currency', 'KES'),
                'exchange_rate' => $payload['exchange_rate'] ?? 1.000000,
                'posted_by' => $status === 'posted' ? $actor->id : null,
                'posted_at' => $status === 'posted' ? now() : null,
                'created_by' => $actor->id,
            ]);

            foreach ($sanitizedLines as $line) {
                $entry->lines()->create($line);
            }

            AuditLogger::record('create', $entry,
                new: [
                    'entry_number' => $number,
                    'status' => $status,
                    'amount' => $totalDebit,
                    'memo' => $memo,
                ],
                module: 'finance', pageKey: 'B12.1',
                reason: "Journal {$number} ({$status}) recorded"
            );

            return $entry->load(['lines.glAccount', 'fiscalPeriod']);
        });
    }

    /**
     * Post a previously saved draft entry.
     */
    public function postDraft(JournalEntry $entry, User $actor): JournalEntry
    {
        if (! $entry->isDraft()) {
            throw ValidationException::withMessages(['entry' => 'Only draft entries can be posted.']);
        }

        // F-7 re-verify period
        $period = FiscalPeriod::query()
            ->where('company_id', $entry->company_id)
            ->where('starts_at', '<=', $entry->entry_date)
            ->where('ends_at', '>=', $entry->entry_date)
            ->first();

        if (! $period || $period->isClosed()) {
            throw ValidationException::withMessages([
                'entry_date' => "Fiscal period for {$entry->entry_date} is closed (F-7).",
            ]);
        }

        return DB::transaction(function () use ($entry, $actor, $period) {
            $locked = JournalEntry::whereKey($entry->id)->lockForUpdate()->firstOrFail();

            $locked->forceFill([
                'status' => 'posted',
                'fiscal_period_id' => $period->id,
                'posted_by' => $actor->id,
                'posted_at' => now(),
            ])->save();

            AuditLogger::record('update', $locked,
                old: ['status' => 'draft'],
                new: ['status' => 'posted'],
                module: 'finance', pageKey: 'B12.1',
                reason: "Journal {$locked->entry_number} posted"
            );

            return $locked->fresh(['lines.glAccount', 'fiscalPeriod']);
        });
    }

    /**
     * Reverse a posted journal entry (F-1).
     *
     * Posts a new reversing entry with swapped debits and credits,
     * mutually linking reverses_id and reversed_by_id.
     */
    public function reverse(JournalEntry $entry, string $reason, User $actor): JournalEntry
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'A reversal reason is mandatory (F-1).']);
        }

        if (! $entry->isPosted()) {
            throw ValidationException::withMessages(['entry' => 'Only posted journal entries can be reversed.']);
        }

        if ($entry->reversed_by_id) {
            throw ValidationException::withMessages(['entry' => 'This journal entry has already been reversed.']);
        }

        $today = now()->toDateString();
        $period = FiscalPeriod::query()
            ->where('company_id', $entry->company_id)
            ->where('starts_at', '<=', $today)
            ->where('ends_at', '>=', $today)
            ->first();

        if (! $period || $period->isClosed()) {
            throw ValidationException::withMessages([
                'fiscal_period' => "Current fiscal period is closed; cannot post reversal (F-7).",
            ]);
        }

        return DB::transaction(function () use ($entry, $reason, $actor, $today, $period) {
            $locked = JournalEntry::whereKey($entry->id)->lockForUpdate()->firstOrFail();
            if ($locked->reversed_by_id) {
                throw ValidationException::withMessages(['entry' => 'This journal entry has already been reversed.']);
            }

            $reversalNumber = NumberSequence::next($locked->company_id, 'JE', ['prefix' => 'JE-', 'pad_length' => 6]);

            $reversal = JournalEntry::create([
                'company_id' => $locked->company_id,
                'branch_id' => $locked->branch_id,
                'entry_number' => $reversalNumber,
                'entry_date' => $today,
                'fiscal_period_id' => $period->id,
                'memo' => "Reversal of {$locked->entry_number}: {$reason}",
                'status' => 'posted',
                'source_type' => $locked->source_type,
                'source_id' => $locked->source_id,
                'reverses_id' => $locked->id,
                'currency' => $locked->currency,
                'exchange_rate' => $locked->exchange_rate,
                'posted_by' => $actor->id,
                'posted_at' => now(),
                'created_by' => $actor->id,
            ]);

            // Swap debits and credits
            foreach ($locked->lines as $line) {
                $reversal->lines()->create([
                    'gl_account_id' => $line->gl_account_id,
                    'cost_center_id' => $line->cost_center_id,
                    'debit' => $line->credit,
                    'credit' => $line->debit,
                    'memo' => "Reversal: {$line->memo}",
                    'display_order' => $line->display_order,
                ]);
            }

            $locked->forceFill([
                'reversed_by_id' => $reversal->id,
            ])->save();

            AuditLogger::record('void', $locked,
                old: ['reversed_by_id' => null],
                new: ['reversed_by_id' => $reversal->id],
                module: 'finance', pageKey: 'B12.1',
                reason: "Journal {$locked->entry_number} reversed by {$reversalNumber}: {$reason}"
            );

            return $reversal->load(['lines.glAccount', 'reverses']);
        });
    }

    /**
     * Account ledger drilldown: lines for a specific GL account with running balance.
     */
    public function accountLedger(GlAccount $account, ?string $from = null, ?string $to = null, ?int $branchId = null): array
    {
        $normalSide = $account->normalSide();

        // Opening balance prior to $from
        $openingQuery = JournalLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_lines.gl_account_id', $account->id)
            ->where('journal_entries.status', 'posted')
            ->when($branchId, fn ($q) => $q->where('journal_entries.branch_id', $branchId));

        if ($from) {
            $openingQuery->where('journal_entries.entry_date', '<', $from);
        } else {
            // If no $from, opening is 0
            $openingQuery->whereRaw('1 = 0');
        }

        $openingTotals = $openingQuery->selectRaw('COALESCE(SUM(debit), 0) as total_dr, COALESCE(SUM(credit), 0) as total_cr')->first();
        $openingDr = (float) ($openingTotals->total_dr ?? 0);
        $openingCr = (float) ($openingTotals->total_cr ?? 0);
        $openingBalance = $normalSide === 'debit' ? ($openingDr - $openingCr) : ($openingCr - $openingDr);

        // Lines in range
        $linesQuery = JournalLine::query()
            ->with(['entry:id,entry_number,entry_date,memo,source_type,source_id', 'costCenter:id,code,name'])
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_lines.gl_account_id', $account->id)
            ->where('journal_entries.status', 'posted')
            ->when($from, fn ($q) => $q->where('journal_entries.entry_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('journal_entries.entry_date', '<=', $to))
            ->when($branchId, fn ($q) => $q->where('journal_entries.branch_id', $branchId))
            ->orderBy('journal_entries.entry_date')
            ->orderBy('journal_entries.id')
            ->orderBy('journal_lines.id')
            ->select('journal_lines.*');

        $running = $openingBalance;
        $periodDr = 0.0;
        $periodCr = 0.0;

        $rows = $linesQuery->get()->map(function (JournalLine $line) use (&$running, &$periodDr, &$periodCr, $normalSide) {
            $dr = (float) $line->debit;
            $cr = (float) $line->credit;
            $periodDr += $dr;
            $periodCr += $cr;

            if ($normalSide === 'debit') {
                $running += ($dr - $cr);
            } else {
                $running += ($cr - $dr);
            }

            return [
                'id' => $line->id,
                'entry_id' => $line->journal_entry_id,
                'entry_number' => $line->entry?->entry_number,
                'entry_date' => $line->entry?->entry_date?->toDateString(),
                'memo' => $line->memo ?: $line->entry?->memo,
                'source_type' => $line->entry?->source_type ? class_basename($line->entry->source_type) : null,
                'source_id' => $line->entry?->source_id,
                'cost_center' => $line->costCenter?->name,
                'debit' => $dr,
                'credit' => $cr,
                'balance' => round($running, 4),
            ];
        });

        $closingBalance = $running;

        return [
            'account' => [
                'id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'type' => $account->type,
                'normal_side' => $normalSide,
            ],
            'opening_balance' => round($openingBalance, 4),
            'period_debit' => round($periodDr, 4),
            'period_credit' => round($periodCr, 4),
            'closing_balance' => round($closingBalance, 4),
            'lines' => $rows,
        ];
    }

    /**
     * Trial balance for period: all accounts with opening, debits, credits, and closing.
     * Invariant: Total Debits == Total Credits.
     */
    public function trialBalance(int $companyId, ?string $from = null, ?string $to = null, ?int $branchId = null): array
    {
        $accounts = GlAccount::query()
            ->where('company_id', $companyId)
            ->where('active', true)
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'type']);

        $rows = [];
        $totOpeningDr = 0.0;
        $totOpeningCr = 0.0;
        $totPeriodDr = 0.0;
        $totPeriodCr = 0.0;
        $totClosingDr = 0.0;
        $totClosingCr = 0.0;

        foreach ($accounts as $acc) {
            $ledger = $this->accountLedger($acc, $from, $to, $branchId);

            $op = $ledger['opening_balance'];
            $dr = $ledger['period_debit'];
            $cr = $ledger['period_credit'];
            $cl = $ledger['closing_balance'];

            // Skip entirely untouched accounts
            if ($op == 0.0 && $dr == 0.0 && $cr == 0.0 && $cl == 0.0) {
                continue;
            }

            $side = $acc->normalSide();

            $opDr = $side === 'debit' && $op > 0 ? $op : ($side === 'credit' && $op < 0 ? abs($op) : 0);
            $opCr = $side === 'credit' && $op > 0 ? $op : ($side === 'debit' && $op < 0 ? abs($op) : 0);

            $clDr = $side === 'debit' && $cl > 0 ? $cl : ($side === 'credit' && $cl < 0 ? abs($cl) : 0);
            $clCr = $side === 'credit' && $cl > 0 ? $cl : ($side === 'debit' && $cl < 0 ? abs($cl) : 0);

            $totOpeningDr += $opDr;
            $totOpeningCr += $opCr;
            $totPeriodDr += $dr;
            $totPeriodCr += $cr;
            $totClosingDr += $clDr;
            $totClosingCr += $clCr;

            $rows[] = [
                'id' => $acc->id,
                'code' => $acc->code,
                'name' => $acc->name,
                'type' => $acc->type,
                'normal_side' => $side,
                'opening_balance' => $op,
                'period_debit' => $dr,
                'period_credit' => $cr,
                'closing_balance' => $cl,
                'closing_debit' => $clDr,
                'closing_credit' => $clCr,
            ];
        }

        return [
            'rows' => $rows,
            'totals' => [
                'opening_debit' => round($totOpeningDr, 2),
                'opening_credit' => round($totOpeningCr, 2),
                'period_debit' => round($totPeriodDr, 2),
                'period_credit' => round($totPeriodCr, 2),
                'closing_debit' => round($totClosingDr, 2),
                'closing_credit' => round($totClosingCr, 2),
                'is_balanced' => abs($totPeriodDr - $totPeriodCr) < 0.01,
            ],
        ];
    }

    /**
     * Resolve a configured GL account alias for a company, auto-seeding starter COA if absent.
     */
    public function resolveAccount(int $companyId, string $alias): GlAccount
    {
        $code = config("finance_postings.accounts.{$alias}", $alias);

        $acc = GlAccount::query()
            ->where('company_id', $companyId)
            ->where('code', $code)
            ->first();

        if (! $acc) {
            $this->seedCompanyCoa($companyId);
            $acc = GlAccount::query()
                ->where('company_id', $companyId)
                ->where('code', $code)
                ->first();
        }

        if (! $acc) {
            throw new \RuntimeException("GL Account for alias '{$alias}' (code {$code}) could not be resolved.");
        }

        return $acc;
    }

    /**
     * Seed starter Chart of Accounts (COA) for a tenant if not present.
     */
    public function seedCompanyCoa(int $companyId): void
    {
        if (GlAccount::where('company_id', $companyId)->exists()) {
            return;
        }

        $accounts = [
            ['1000', 'Assets', 'asset', false, 10],
            ['1100', 'Cash on Hand', 'asset', true, 20],
            ['1110', 'Bank - Operating Account', 'asset', true, 30],
            ['1120', 'Accounts Receivable - Patients', 'asset', true, 40],
            ['1130', 'Accounts Receivable - Insurers & Sponsors', 'asset', true, 50],
            ['1140', 'Pharmacy & Medical Inventory', 'asset', true, 60],
            ['1200', 'Property, Plant & Equipment', 'asset', false, 70],

            ['2000', 'Liabilities', 'liability', false, 100],
            ['2100', 'Accounts Payable - Suppliers', 'liability', true, 110],
            ['2200', 'Patient Deposits Held', 'liability', true, 120],
            ['2300', 'Tax & VAT Payable', 'liability', true, 130],
            ['2400', 'Accrued Expenses', 'liability', false, 140],

            ['3000', 'Equity', 'equity', false, 200],
            ['3100', 'Retained Earnings', 'equity', true, 210],
            ['3200', 'Owner / Share Capital', 'equity', false, 220],

            ['4000', 'Revenue', 'revenue', false, 300],
            ['4100', 'Consultation & Outpatient Revenue', 'revenue', true, 310],
            ['4200', 'Pharmacy & Drug Sales Revenue', 'revenue', true, 320],
            ['4300', 'Laboratory Revenue', 'revenue', true, 330],
            ['4400', 'Radiology & Imaging Revenue', 'revenue', true, 340],
            ['4500', 'Procedure & Surgical Revenue', 'revenue', true, 350],
            ['4600', 'Inpatient & Nursing Revenue', 'revenue', true, 360],
            ['4900', 'Other Operating Income', 'revenue', true, 390],

            ['5000', 'Expenses', 'expense', false, 400],
            ['5100', 'Cost of Goods Sold - Pharmaceuticals', 'expense', true, 410],
            ['5200', 'Stock Expiry & Write-offs', 'expense', true, 420],
            ['5300', 'Medical & Surgical Supplies', 'expense', false, 430],
            ['5400', 'Staff Salaries & Benefits', 'expense', false, 440],
            ['5500', 'Utilities & Facility Expenses', 'expense', false, 450],
            ['5600', 'Maintenance & Repairs', 'expense', false, 460],
            ['5900', 'General & Administrative Expenses', 'expense', true, 490],
        ];

        foreach ($accounts as [$code, $name, $type, $isSystem, $order]) {
            GlAccount::firstOrCreate(
                ['company_id' => $companyId, 'code' => $code],
                ['name' => $name, 'type' => $type, 'is_system' => $isSystem, 'display_order' => $order, 'active' => true]
            );
        }
    }

    /**
     * Standardized event-driven GL posting engine.
     */
    public function postFor(string $event, Model $source, array $params, User $actor): ?JournalEntry
    {
        $companyId = $source->company_id ?? TenantContext::companyId() ?? $actor->company_id;
        $branchId = $source->branch_id ?? TenantContext::branchId() ?? $actor->branch_id;
        $today = now()->toDateString();

        switch ($event) {
            case 'payment.posted':
                /** @var \App\Models\Payment $source */
                $amount = round((float) $source->amount, 2);
                if ($amount <= 0 || $source->method === 'deposit') {
                    return null;
                }
                $method = $source->method;
                $arAcc = $this->resolveAccount($companyId, 'ar_patients');
                if (in_array($method, ['bank', 'card'], true)) {
                    $drAcc = ($source->bank_account_id && $source->bankAccount?->gl_account_id)
                        ? $source->bankAccount->glAccount
                        : $this->resolveAccount($companyId, 'bank');
                } else {
                    $drAcc = $this->resolveAccount($companyId, 'cash');
                }

                return $this->post([
                    'entry_date' => $source->received_at ? $source->received_at->toDateString() : $today,
                    'memo' => "Payment {$source->receipt_number} ({$method})",
                    'branch_id' => $branchId,
                    'source' => $source,
                    'lines' => [
                        ['gl_account_id' => $drAcc->id, 'debit' => $amount, 'credit' => 0],
                        ['gl_account_id' => $arAcc->id, 'debit' => 0, 'credit' => $amount],
                    ],
                ], $actor);

            case 'payment.reversed':
                /** @var \App\Models\Payment $source */
                $entry = JournalEntry::where('source_type', $source::class)
                    ->where('source_id', $source->id)
                    ->whereNull('reversed_by_id')
                    ->first();
                if ($entry) {
                    return $this->reverse($entry, $params['reason'] ?? 'Payment reversed', $actor);
                }

                return null;

            case 'deposit.received':
                /** @var \App\Models\PatientDeposit $source */
                $amount = round((float) $source->amount, 2);
                if ($amount <= 0) {
                    return null;
                }
                $drAcc = in_array($source->method, ['bank', 'card'], true)
                    ? $this->resolveAccount($companyId, 'bank')
                    : $this->resolveAccount($companyId, 'cash');
                $depAcc = $this->resolveAccount($companyId, 'patient_deposits');

                return $this->post([
                    'entry_date' => $source->received_at ? $source->received_at->toDateString() : $today,
                    'memo' => "Deposit {$source->receipt_number}",
                    'branch_id' => $branchId,
                    'source' => $source,
                    'lines' => [
                        ['gl_account_id' => $drAcc->id, 'debit' => $amount, 'credit' => 0],
                        ['gl_account_id' => $depAcc->id, 'debit' => 0, 'credit' => $amount],
                    ],
                ], $actor);

            case 'deposit.refunded':
                /** @var \App\Models\PatientDeposit $source */
                $amount = round((float) ($params['amount'] ?? $source->amount), 2);
                if ($amount <= 0) {
                    return null;
                }
                $depAcc = $this->resolveAccount($companyId, 'patient_deposits');
                $crAcc = in_array($params['method'] ?? 'cash', ['bank', 'card'], true)
                    ? $this->resolveAccount($companyId, 'bank')
                    : $this->resolveAccount($companyId, 'cash');

                return $this->post([
                    'entry_date' => $today,
                    'memo' => "Deposit refund {$source->receipt_number}: ".($params['reason'] ?? ''),
                    'branch_id' => $branchId,
                    'source' => $source,
                    'lines' => [
                        ['gl_account_id' => $depAcc->id, 'debit' => $amount, 'credit' => 0],
                        ['gl_account_id' => $crAcc->id, 'debit' => 0, 'credit' => $amount],
                    ],
                ], $actor);

            case 'deposit.applied':
                /** @var \App\Models\DepositApplication $source */
                $amount = round((float) $source->amount, 2);
                if ($amount <= 0) {
                    return null;
                }
                $depAcc = $this->resolveAccount($companyId, 'patient_deposits');
                $arAcc = $this->resolveAccount($companyId, 'ar_patients');

                return $this->post([
                    'entry_date' => $today,
                    'memo' => "Deposit applied to invoice #{$source->invoice_id}",
                    'branch_id' => $branchId,
                    'source' => $source,
                    'lines' => [
                        ['gl_account_id' => $depAcc->id, 'debit' => $amount, 'credit' => 0],
                        ['gl_account_id' => $arAcc->id, 'debit' => 0, 'credit' => $amount],
                    ],
                ], $actor);

            case 'refund.issued':
                /** @var \App\Models\Invoice $source */
                $amount = round((float) ($params['amount'] ?? 0), 2);
                if ($amount <= 0) {
                    return null;
                }
                $arAcc = $this->resolveAccount($companyId, 'ar_patients');
                $crAcc = in_array($params['method'] ?? 'cash', ['bank', 'card'], true)
                    ? $this->resolveAccount($companyId, 'bank')
                    : $this->resolveAccount($companyId, 'cash');

                return $this->post([
                    'entry_date' => $today,
                    'memo' => "Invoice #{$source->id} refund: ".($params['reason'] ?? ''),
                    'branch_id' => $branchId,
                    'source' => $source,
                    'lines' => [
                        ['gl_account_id' => $arAcc->id, 'debit' => $amount, 'credit' => 0],
                        ['gl_account_id' => $crAcc->id, 'debit' => 0, 'credit' => $amount],
                    ],
                ], $actor);

            case 'supplier_invoice.matched':
                /** @var \App\Models\SupplierInvoice $source */
                $amount = round((float) $source->total, 2);
                if ($amount <= 0) {
                    return null;
                }
                $invAcc = $this->resolveAccount($companyId, 'inventory');
                $apAcc = $this->resolveAccount($companyId, 'ap_suppliers');

                return $this->post([
                    'entry_date' => $source->invoice_date ? $source->invoice_date->toDateString() : $today,
                    'memo' => "Supplier invoice {$source->invoice_number} ({$source->supplier?->name})",
                    'branch_id' => $branchId,
                    'source' => $source,
                    'lines' => [
                        ['gl_account_id' => $invAcc->id, 'debit' => $amount, 'credit' => 0],
                        ['gl_account_id' => $apAcc->id, 'debit' => 0, 'credit' => $amount],
                    ],
                ], $actor);

            case 'supplier_payment.posted':
                /** @var \App\Models\SupplierPayment $source */
                $amount = round((float) $source->amount, 2);
                if ($amount <= 0) {
                    return null;
                }
                $apAcc = $this->resolveAccount($companyId, 'ap_suppliers');
                if (in_array($source->method, ['bank', 'cheque'], true)) {
                    $crAcc = ($source->bank_account_id && $source->bankAccount?->gl_account_id)
                        ? $source->bankAccount->glAccount
                        : $this->resolveAccount($companyId, 'bank');
                } else {
                    $crAcc = $this->resolveAccount($companyId, 'cash');
                }

                return $this->post([
                    'entry_date' => $source->paid_at ? $source->paid_at->toDateString() : $today,
                    'memo' => "Supplier payment {$source->payment_number} ({$source->method})",
                    'branch_id' => $branchId,
                    'source' => $source,
                    'lines' => [
                        ['gl_account_id' => $apAcc->id, 'debit' => $amount, 'credit' => 0],
                        ['gl_account_id' => $crAcc->id, 'debit' => 0, 'credit' => $amount],
                    ],
                ], $actor);

            case 'supplier_payment.reversed':
                /** @var \App\Models\SupplierPayment $source */
                $entry = JournalEntry::where('source_type', $source::class)
                    ->where('source_id', $source->id)
                    ->whereNull('reversed_by_id')
                    ->first();
                if ($entry) {
                    return $this->reverse($entry, $params['reason'] ?? 'Supplier payment reversed', $actor);
                }

                return null;

            case 'supplier_return.dispatched':
                /** @var \App\Models\SupplierReturn $source */
                $amount = round((float) $source->credit_total, 2);
                if ($amount <= 0) {
                    return null;
                }
                $apAcc = $this->resolveAccount($companyId, 'ap_suppliers');
                $invAcc = $this->resolveAccount($companyId, 'inventory');

                return $this->post([
                    'entry_date' => $today,
                    'memo' => "Supplier return {$source->return_number}",
                    'branch_id' => $branchId,
                    'source' => $source,
                    'lines' => [
                        ['gl_account_id' => $apAcc->id, 'debit' => $amount, 'credit' => 0],
                        ['gl_account_id' => $invAcc->id, 'debit' => 0, 'credit' => $amount],
                    ],
                ], $actor);

            case 'claim.submitted':
                /** @var \App\Models\InsuranceClaim $source */
                $amount = round((float) $source->claimed_amount, 2);
                if ($amount <= 0) {
                    return null;
                }
                $arIns = $this->resolveAccount($companyId, 'ar_insurers');
                $arPat = $this->resolveAccount($companyId, 'ar_patients');

                return $this->post([
                    'entry_date' => $today,
                    'memo' => "Insurance claim {$source->claim_number}",
                    'branch_id' => $branchId,
                    'source' => $source,
                    'lines' => [
                        ['gl_account_id' => $arIns->id, 'debit' => $amount, 'credit' => 0],
                        ['gl_account_id' => $arPat->id, 'debit' => 0, 'credit' => $amount],
                    ],
                ], $actor);

            case 'claim.remitted':
                /** @var \App\Models\InsuranceClaim $source */
                $received = round((float) ($params['received_amount'] ?? $source->approved_amount ?? $source->claimed_amount), 2);
                $shortfall = round((float) ($params['shortfall'] ?? 0), 2);
                $claimed = round((float) $source->claimed_amount, 2);
                if ($claimed <= 0) {
                    return null;
                }

                $bankAcc = $this->resolveAccount($companyId, 'bank');
                $arIns = $this->resolveAccount($companyId, 'ar_insurers');
                $lines = [
                    ['gl_account_id' => $bankAcc->id, 'debit' => $received, 'credit' => 0],
                ];
                if ($shortfall > 0) {
                    $expAcc = $this->resolveAccount($companyId, 'expense_general');
                    $lines[] = ['gl_account_id' => $expAcc->id, 'debit' => $shortfall, 'credit' => 0];
                }
                $lines[] = ['gl_account_id' => $arIns->id, 'debit' => 0, 'credit' => $claimed];

                return $this->post([
                    'entry_date' => $today,
                    'memo' => "Claim remittance {$source->claim_number}",
                    'branch_id' => $branchId,
                    'source' => $source,
                    'lines' => $lines,
                ], $actor);

            case 'stock.writeoff':
                $amount = round((float) ($params['amount'] ?? 0), 2);
                if ($amount <= 0) {
                    return null;
                }
                $expAcc = $this->resolveAccount($companyId, 'stock_writeoff');
                $invAcc = $this->resolveAccount($companyId, 'inventory');

                return $this->post([
                    'entry_date' => $today,
                    'memo' => 'Stock write-off: '.($params['reason'] ?? 'expired/damaged'),
                    'branch_id' => $branchId,
                    'source' => $source,
                    'lines' => [
                        ['gl_account_id' => $expAcc->id, 'debit' => $amount, 'credit' => 0],
                        ['gl_account_id' => $invAcc->id, 'debit' => 0, 'credit' => $amount],
                    ],
                ], $actor);

            case 'invoice.billed':
                /** @var \App\Models\Invoice $source */
                $total = round((float) $source->total, 2);
                if ($total <= 0) {
                    return null;
                }

                $arPat = $this->resolveAccount($companyId, 'ar_patients');
                $source->loadMissing(['items.serviceItem']);

                $revGroups = [];
                foreach ($source->items as $item) {
                    $itemTotal = round((float) $item->subtotal, 2);
                    if ($itemTotal <= 0) {
                        continue;
                    }

                    $glAccId = null;
                    if ($item->serviceItem?->gl_account_id) {
                        $glAccId = $item->serviceItem->gl_account_id;
                    } elseif ($item->drug_id) {
                        $glAccId = $this->resolveAccount($companyId, 'rev_pharmacy')->id;
                    } else {
                        $trigger = $item->serviceItem?->billing_trigger;
                        if (in_array($trigger, ['consult', 'registration'], true)) {
                            $glAccId = $this->resolveAccount($companyId, 'rev_consultation')->id;
                        } else {
                            $glAccId = $this->resolveAccount($companyId, 'rev_other')->id;
                        }
                    }

                    $revGroups[$glAccId] = round(($revGroups[$glAccId] ?? 0) + $itemTotal, 2);
                }

                if (empty($revGroups)) {
                    $revGroups[$this->resolveAccount($companyId, 'rev_other')->id] = $total;
                }

                $lines = [
                    ['gl_account_id' => $arPat->id, 'debit' => $total, 'credit' => 0],
                ];
                foreach ($revGroups as $glId => $crAmt) {
                    $lines[] = ['gl_account_id' => $glId, 'debit' => 0, 'credit' => $crAmt];
                }

                return $this->post([
                    'entry_date' => $source->invoice_date ? $source->invoice_date->toDateString() : $today,
                    'memo' => "Invoice {$source->invoice_number} charges",
                    'branch_id' => $branchId,
                    'source' => $source,
                    'lines' => $lines,
                ], $actor);

            default:
                return null;
        }
    }
}
