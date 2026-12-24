<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\JournalEntry;
use App\Models\NumberSequence;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\Staff;
use App\Models\StaffSalaryProfile;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * B13.4 — Payroll engine.
 *
 * Flow: prepare (draft) → calculate (payslips from salary profiles +
 * VERIFIED B13.1 attendance) → approve (Z-4, posts the accrual voucher
 * to B12 GL) → markPaid (posts the settlement voucher).
 *
 *   Approve:  DR 5400 Staff Salaries & Benefits  = gross − unpaid absences
 *             CR 2300 Tax & Statutory Payable     = PAYE + NSSF + SHIF + levy
 *             CR 2400 Accrued Expenses            = net pay + other deductions
 *   Pay:      DR 2400 Accrued Expenses            = net pay
 *             CR bank GL                          = net pay
 *
 * Rules: F-1 seal on approve (model + service), F-7 via GlService period
 * check, F-9 PAY-* / PSLIP-* atomic numbers, Z-4 preparer ≠ approver,
 * P-1/P-6 handled by B13.4 capability + masked profile fields.
 */
class PayrollService
{
    public function __construct(
        private readonly GlService $gl,
        private readonly AttendanceService $attendance,
    ) {}

    /**
     * Create a draft run for a branch+month and calculate it in one step.
     * One live (non-cancelled) run per branch+month (K-4 row lock).
     *
     * @return array{run: PayrollRun, warnings: array<int, string>}
     */
    public function prepare(string $periodMonth, ?array $staffIds, ?string $notes, User $actor): array
    {
        if (! preg_match('/^\d{4}-\d{2}$/', $periodMonth)) {
            throw ValidationException::withMessages(['period_month' => 'Period must be YYYY-MM.']);
        }
        $companyId = TenantContext::companyId() ?? $actor->company_id;
        $branchId = TenantContext::branchId() ?? $actor->branch_id;

        return DB::transaction(function () use ($periodMonth, $staffIds, $notes, $actor, $companyId, $branchId) {
            $clash = PayrollRun::withoutGlobalScopes()
                ->where('company_id', $companyId)->where('branch_id', $branchId)
                ->where('period_month', $periodMonth)
                ->where('status', '!=', 'cancelled')
                ->lockForUpdate()->first();
            if ($clash) {
                throw ValidationException::withMessages([
                    'period_month' => "A live run already exists for {$periodMonth} ({$clash->run_number}, {$clash->status}).",
                ]);
            }

            $run = PayrollRun::create([
                'run_number' => NumberSequence::next($companyId, 'PAY', ['prefix' => 'PAY-', 'pad_length' => 6]),
                'period_month' => $periodMonth,
                'status' => 'draft',
                'notes' => $notes,
                'prepared_by' => $actor->id,
            ]);

            AuditLogger::record('create', $run,
                new: ['run_number' => $run->run_number, 'period' => $periodMonth],
                module: 'hr', pageKey: 'B13.4', reason: "Payroll {$run->run_number} opened", user: $actor);

            return $this->calculate($run, $actor, $staffIds);
        });
    }

    /**
     * (Re)build payslips from salary profiles + verified attendance.
     * Draft/calculated runs only — sealed runs refuse (F-1).
     *
     * @return array{run: PayrollRun, warnings: array<int, string>}
     */
    public function calculate(PayrollRun $run, ?User $actor = null, ?array $staffIds = null): array
    {
        if (! $run->isEditable()) {
            throw ValidationException::withMessages(['run' => "Run is {$run->status} — only draft/calculated runs recalculate."]);
        }

        return DB::transaction(function () use ($run, $actor, $staffIds) {
            $run = PayrollRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            [$from, $to] = [Carbon::parse($run->period_month.'-01')->toDateString(), Carbon::parse($run->period_month.'-01')->endOfMonth()->toDateString()];

            [$staff, $warnings] = $this->payableStaff($run, $staffIds);
            if ($staff->isEmpty()) {
                throw ValidationException::withMessages(['staff' => 'No payable staff — nobody has an active salary profile for this facility.']);
            }

            // Rebuild: drop unsealed slips, keep none sealed (draft runs only).
            $run->payslips()->delete();
            $run->payslips()->createMany(
                $staff->map(fn ($s) => $this->computeSlip($run, $s, $from, $to))->all()
            );

            $run->load('payslips');
            $run->update([
                'status' => 'calculated',
                'calculated_at' => now(),
                'staff_count' => $run->payslips->count(),
                'total_basic' => $run->payslips->sum('base_salary'),
                'total_allowances' => $run->payslips->sum('allowances_total'),
                'total_overtime' => $run->payslips->sum('overtime_pay'),
                'total_gross' => $run->payslips->sum('gross_pay'),
                'total_paye' => $run->payslips->sum('paye'),
                'total_nssf' => $run->payslips->sum('nssf'),
                'total_nhif' => $run->payslips->sum('nhif'),
                'total_housing_levy' => $run->payslips->sum('housing_levy'),
                'total_other_deductions' => $run->payslips->sum(fn ($p) => $p->deductions_total - $p->paye - $p->nssf - $p->nhif - $p->housing_levy - $p->absence_deduction),
                'total_deductions' => $run->payslips->sum('deductions_total'),
                'total_net' => $run->payslips->sum('net_pay'),
            ]);

            AuditLogger::record('update', $run,
                new: ['status' => 'calculated', 'staff' => $run->staff_count,
                    'gross' => $run->total_gross, 'net' => $run->total_net],
                module: 'hr', pageKey: 'B13.4', reason: "Payroll {$run->run_number} calculated", user: $actor);

            return ['run' => $run->fresh('payslips.staff'), 'warnings' => $warnings];
        });
    }

    /**
     * Approve: seals the run + payslips and posts the accrual voucher (Z-4).
     */
    public function approve(PayrollRun $run, User $actor): PayrollRun
    {
        if ($run->status !== 'calculated') {
            throw ValidationException::withMessages(['run' => 'Only a calculated run can be approved.']);
        }
        if ($run->prepared_by === $actor->id) {
            throw ValidationException::withMessages(['run' => 'The preparer cannot approve their own payroll run (Z-4).']);
        }

        return DB::transaction(function () use ($run, $actor) {
            $run = PayrollRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($run->status !== 'calculated') {
                throw ValidationException::withMessages(['run' => 'Run state changed — recalculate before approving.']);
            }

            $entryDate = Carbon::parse($run->period_month.'-01')->endOfMonth()->toDateString();
            $absences = (float) $run->payslips->sum('absence_deduction');
            $statutory = round((float) $run->total_paye + (float) $run->total_nssf + (float) $run->total_nhif + (float) $run->total_housing_levy, 2);
            $payable = round((float) $run->total_net + (float) $run->total_other_deductions, 2);
            $expense = round((float) $run->total_gross - $absences, 2);

            // F-7 enforced inside GlService::post (closed period → refuse).
            $entry = $this->gl->post([
                'entry_date' => $entryDate,
                'memo' => "Payroll {$run->run_number} — {$run->period_month} (accrual)",
                'branch_id' => $run->branch_id,
                'source' => $run,
                'lines' => [
                    ['gl_account_id' => $this->gl->resolveAccount($run->company_id, 'salaries_expense')->id, 'debit' => $expense, 'memo' => 'Earned salaries & wages'],
                    ['gl_account_id' => $this->gl->resolveAccount($run->company_id, 'statutory_payable')->id, 'credit' => $statutory, 'memo' => 'PAYE + NSSF + SHIF + Housing Levy'],
                    ['gl_account_id' => $this->gl->resolveAccount($run->company_id, 'payroll_accrual')->id, 'credit' => $payable, 'memo' => 'Net pay + other deductions accrued'],
                ],
            ], $actor);

            $run->update([
                'status' => 'approved',
                'approved_by' => $actor->id,
                'approved_at' => now(),
                'journal_entry_id' => $entry->id,
                'fiscal_period_id' => $entry->fiscal_period_id,
            ]);
            $run->payslips()->update(['status' => 'approved']);

            AuditLogger::record('approve', $run,
                new: ['status' => 'approved', 'journal' => $entry->entry_number],
                module: 'hr', pageKey: 'B13.4', reason: "Payroll {$run->run_number} approved — JE {$entry->entry_number}", user: $actor);

            return $run->fresh(['payslips', 'journalEntry']);
        });
    }

    /**
     * Settle an approved run: DR accrued payroll / CR bank GL (F-7 checked).
     */
    public function markPaid(PayrollRun $run, int $bankAccountId, User $actor): PayrollRun
    {
        if ($run->status !== 'approved') {
            throw ValidationException::withMessages(['run' => 'Only an approved run can be marked paid.']);
        }
        $bank = BankAccount::where('company_id', $run->company_id)->where('active', true)->find($bankAccountId);
        if (! $bank) {
            throw ValidationException::withMessages(['bank_account_id' => 'Unknown or inactive bank account.']);
        }

        return DB::transaction(function () use ($run, $bank, $actor) {
            $run = PayrollRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($run->status !== 'approved') {
                throw ValidationException::withMessages(['run' => 'Run state changed — cannot mark paid.']);
            }

            $bankGl = $bank->gl_account_id
                ? $bank->glAccount
                : $this->gl->resolveAccount($run->company_id, 'bank');

            $entry = $this->gl->post([
                'entry_date' => now()->toDateString(),
                'memo' => "Payroll {$run->run_number} — {$run->period_month} (net pay settlement via {$bank->name})",
                'branch_id' => $run->branch_id,
                'source' => $run,
                'lines' => [
                    ['gl_account_id' => $this->gl->resolveAccount($run->company_id, 'payroll_accrual')->id, 'debit' => (float) $run->total_net, 'memo' => 'Net pay disbursed'],
                    ['gl_account_id' => $bankGl->id, 'credit' => (float) $run->total_net, 'memo' => "Paid via {$bank->name}"],
                ],
            ], $actor);

            $run->update([
                'status' => 'paid',
                'paid_by' => $actor->id,
                'paid_at' => now(),
                'bank_account_id' => $bank->id,
                'payment_journal_entry_id' => $entry->id,
            ]);
            $run->payslips()->where('status', 'approved')->update(['status' => 'paid']);

            AuditLogger::record('update', $run,
                new: ['status' => 'paid', 'journal' => $entry->entry_number, 'bank' => $bank->name],
                module: 'hr', pageKey: 'B13.4', reason: "Payroll {$run->run_number} settled — JE {$entry->entry_number}", user: $actor);

            return $run->fresh(['payslips', 'paymentJournalEntry', 'bankAccount']);
        });
    }

    /** Cancel a draft/calculated run with a mandatory reason (audited). */
    public function cancel(PayrollRun $run, string $reason, User $actor): PayrollRun
    {
        if (! in_array($run->status, ['draft', 'calculated'], true)) {
            throw ValidationException::withMessages(['run' => "A {$run->status} run cannot be cancelled — post a supplementary run instead."]);
        }
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A cancellation reason is required.']);
        }

        return DB::transaction(function () use ($run, $reason, $actor) {
            $run = PayrollRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            $run->payslips()->delete();
            $run->update([
                'status' => 'cancelled',
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
                'cancel_reason' => trim($reason),
            ]);

            AuditLogger::record('void', $run,
                new: ['status' => 'cancelled', 'reason' => $reason],
                module: 'hr', pageKey: 'B13.4', reason: "Payroll {$run->run_number} cancelled", user: $actor);

            return $run->fresh();
        });
    }

    /**
     * Bank bulk-payment rows for an approved/paid run (B13.4.export).
     * Full account numbers are read server-side only for this export (P-6).
     *
     * @return array<int, array<string, mixed>>
     */
    public function bankRows(PayrollRun $run): array
    {
        if (! in_array($run->status, ['approved', 'paid'], true)) {
            throw ValidationException::withMessages(['run' => 'Bank export is available once the run is approved.']);
        }

        return $run->payslips()->with('staff.salaryProfile')->get()
            ->filter(fn ($p) => $p->net_pay > 0)
            ->map(fn ($p) => [
                'payslip_number' => $p->payslip_number,
                'staff_code' => $p->staff?->code,
                'staff_name' => $p->staff?->name,
                'bank_name' => $p->staff?->salaryProfile?->bank_name,
                'account_number' => $p->staff?->salaryProfile?->bank_account_no, // explicit decrypt, server-side only
                'net_pay' => (float) $p->net_pay,
                'reference' => "{$run->run_number}/{$p->payslip_number}",
            ])->values()->all();
    }

    /** The PSLIP a logged-in employee may self-view (P-1: own staff link only). */
    public function visibleToEmployee(Payslip $payslip, User $user): bool
    {
        return $payslip->staff?->user_id === $user->id;
    }

    // ---------------------------------------------------------------------

    /**
     * Staff payable at this run's branch: active, not exited/suspended,
     * facility-eligible (empty facilities = all sites), with an ACTIVE
     * salary profile. Returns [Collection $staff, array $warnings].
     *
     * @return array{0: Collection<int, Staff>, 1: array<int, string>}
     */
    protected function payableStaff(PayrollRun $run, ?array $staffIds): array
    {
        $query = Staff::where('company_id', $run->company_id)
            ->where('active', true)
            ->whereNotIn('employment_status', ['exited', 'suspended'])
            ->with(['facilities:id', 'salaryProfile'])
            ->orderBy('name');
        if ($staffIds !== null && $staffIds !== []) {
            $query->whereIn('id', $staffIds);
        }

        $staff = $query->get();
        $warnings = [];

        return [
            $staff->filter(function ($s) use ($run, &$warnings) {
                if ($s->facilities->isNotEmpty() && ! $s->facilities->contains('id', $run->branch_id)) {
                    $warnings[] = "{$s->name} skipped — not assigned to this facility.";

                    return false;
                }
                if (! $s->salaryProfile || ! $s->salaryProfile->active) {
                    $warnings[] = "{$s->name} skipped — no active salary profile.";

                    return false;
                }

                return true;
            })->values(),
            $warnings,
        ];
    }

    /** Compute one payslip's figures (no persistence). */
    protected function computeSlip(PayrollRun $run, Staff $staff, string $from, string $to): array
    {
        $profile = $staff->salaryProfile;
        $cfg = config('payroll');
        $inputs = $this->attendance->payrollInputs($staff->id, $from, $to);

        $workDays = max((float) $cfg['working_days_per_month'], 1);
        $stdHours = max((float) $cfg['standard_hours_per_day'], 1);

        // Base: salaried/contract staff earn the profile base; hourly staff
        // earn rate × verified worked hours.
        $base = (float) $profile->base_salary;
        if ($profile->salary_type === 'hourly') {
            $base = round((float) $profile->hourly_rate * ($inputs['worked_minutes'] / 60), 2);
        }

        $allowances = collect($profile->fixed_allowances ?? [])->values();
        $allowancesTotal = round($allowances->sum(fn ($a) => (float) ($a['amount'] ?? 0)), 2);

        // Overtime: verified minutes × hourly equivalent × multiplier.
        $hourlyEquiv = $profile->salary_type === 'hourly'
            ? (float) $profile->hourly_rate
            : ($workDays * $stdHours > 0 ? $base / ($workDays * $stdHours) : 0.0);
        $overtimeHours = round($inputs['overtime_minutes'] / 60, 2);
        $overtimePay = round($overtimeHours * $hourlyEquiv * (float) $cfg['overtime']['multiplier'], 2);

        $gross = round($base + $allowancesTotal + $overtimePay, 2);

        // Statutory (employee shares).
        $nssf = min(round($gross * $cfg['nssf']['employee_rate'], 2), round($cfg['nssf']['upper_earnings_limit'] * $cfg['nssf']['employee_rate'], 2));
        $nhif = $gross > 0 ? max(round($gross * $cfg['shif']['rate'], 2), (float) $cfg['shif']['minimum']) : 0.0;
        $housing = round($gross * $cfg['housing_levy']['rate'], 2);
        $taxable = max(round($gross - $nssf, 2), 0.0);
        $paye = max(round($this->bandTax($taxable) - (float) $cfg['paye']['personal_relief'], 2), 0.0);

        // Unpaid absences prorate the base (hourly staff already earn
        // per worked hour — no double-count).
        $absence = $profile->salary_type === 'hourly' ? 0.0
            : round(($base / $workDays) * $inputs['days_absent'], 2);

        $fixedDeductions = collect($profile->fixed_deductions ?? [])->values();
        $fixedTotal = round($fixedDeductions->sum(fn ($d) => (float) ($d['amount'] ?? 0)), 2);

        $deductions = collect([
            ['name' => 'PAYE', 'amount' => $paye],
            ['name' => 'NSSF', 'amount' => $nssf],
            ['name' => 'SHIF', 'amount' => $nhif],
            ['name' => 'Housing Levy', 'amount' => $housing],
            ['name' => 'Unpaid Absence', 'amount' => $absence],
        ])->merge($fixedDeductions)->filter(fn ($d) => (float) $d['amount'] > 0)->values();

        $deductionsTotal = round($paye + $nssf + $nhif + $housing + $absence + $fixedTotal, 2);
        $net = round($gross - $deductionsTotal, 2);

        return [
            'staff_id' => $staff->id,
            'payslip_number' => NumberSequence::next($run->company_id, 'PSLIP', ['prefix' => 'PSLIP-', 'pad_length' => 6]),
            'base_salary' => $base,
            'allowances' => $allowances->all(),
            'allowances_total' => $allowancesTotal,
            'overtime_hours' => $overtimeHours,
            'overtime_pay' => $overtimePay,
            'absence_deduction' => $absence,
            'gross_pay' => $gross,
            'taxable_pay' => $taxable,
            'paye' => $paye,
            'nssf' => $nssf,
            'nhif' => $nhif,
            'housing_levy' => $housing,
            'deductions' => $deductions->all(),
            'deductions_total' => $deductionsTotal,
            'net_pay' => $net,
            'days_worked' => $inputs['days_worked'],
            'days_absent' => $inputs['days_absent'],
            'days_leave' => $inputs['days_leave'],
            'status' => 'draft',
        ];
    }

    /** Progressive monthly PAYE across configured bands. */
    protected function bandTax(float $taxable): float
    {
        $tax = 0.0;
        $lower = 0.0;
        foreach (config('payroll.paye.bands', []) as $band) {
            $upper = $band['up_to'] ?? PHP_FLOAT_MAX;
            if ($taxable <= $lower) {
                break;
            }
            $tax += (min($taxable, $upper) - $lower) * (float) $band['rate'];
            $lower = $upper;
        }

        return round($tax, 4);
    }
}
