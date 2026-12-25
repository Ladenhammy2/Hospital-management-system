<?php

namespace App\Http\Controllers;

use App\Models\BankAccount;
use App\Models\Payslip;
use App\Models\PayrollRun;
use App\Models\Staff;
use App\Models\StaffSalaryProfile;
use App\Services\AuditLogger;
use App\Services\PayrollService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** B13.4 — Payroll. The engine lives in PayrollService (K-4); route-bound
 *  runs/payslips resolve through tenant scopes (foreign = 404). Salary
 *  profile sensitive fields are write-only here — never re-rendered (P-5). */
class PayrollController extends Controller
{
    public function __construct(private readonly PayrollService $service) {}

    /** GET /hr/payroll — run register + salary profile directory. */
    public function index(Request $request): Response
    {
        $runs = PayrollRun::query()
            ->with(['payslips:id,payroll_run_id,net_pay', 'preparedBy:id,name', 'approvedBy:id,name'])
            ->when($request->query('month'), fn ($q, $m) => $q->where('period_month', $m))
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->latest('period_month')->latest('id')
            ->paginate(15)->withQueryString();

        $profiles = StaffSalaryProfile::query()
            ->with('staff:id,code,name,department_id,active,employment_status', 'staff.department:id,name')
            ->get()->map(fn ($p) => [
                'id' => $p->id,
                'staff_id' => $p->staff_id,
                'staff' => $p->staff,
                'salary_type' => $p->salary_type,
                'base_salary' => $p->base_salary,
                'hourly_rate' => $p->hourly_rate,
                'allowances' => $p->fixed_allowances ?? [],
                'deductions' => $p->fixed_deductions ?? [],
                'effective_from' => $p->effective_from?->toDateString(),
                'active' => $p->active,
                // Masked only — full sensitive values never leave the server (P-5).
                'bank_name' => $p->bank_name,
                'bank_account' => $p->maskedBankAccount(),
                'tax_pin' => $p->maskedTaxPin(),
                'nssf_no' => $p->maskedNssfNo(),
                'nhif_no' => $p->maskedNhifNo(),
            ]);

        $unprofiled = Staff::query()->where('active', true)
            ->whereNotIn('employment_status', ['exited', 'suspended'])
            ->whereDoesntHave('salaryProfile')
            ->orderBy('name')->get(['id', 'code', 'name', 'department_id']);

        return Inertia::render('HR/Payroll/Index', [
            'runs' => $runs,
            'profiles' => $profiles,
            'unprofiled' => $unprofiled,
            'filters' => $request->only('month', 'status'),
        ]);
    }

    /** POST /hr/payroll — open + calculate a month. */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'period_month' => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'],
            'staff_ids' => 'nullable|array',
            'staff_ids.*' => 'integer',
            'notes' => 'nullable|string|max:500',
        ]);

        $result = $this->service->prepare($data['period_month'], $data['staff_ids'] ?? null, $data['notes'] ?? null, $request->user());
        $run = $result['run'];

        return redirect()->route('hr.payroll.show', $run)
            ->with('success', "Payroll {$run->run_number} calculated — {$run->staff_count} staff, net {$run->total_net}.")
            ->with('warnings', $result['warnings']);
    }

    /** GET /hr/payroll/{run} — payslip review. */
    public function show(PayrollRun $run): Response
    {
        $run->load(['payslips.staff:id,code,name,department_id', 'payslips.staff.department:id,name',
            'preparedBy:id,name', 'approvedBy:id,name', 'paidBy:id,name',
            'journalEntry:id,entry_number,entry_date,status', 'paymentJournalEntry:id,entry_number',
            'bankAccount:id,name,bank_name', 'fiscalPeriod:id,code,status']);

        return Inertia::render('HR/Payroll/Show', [
            'run' => $run,
            'bankAccounts' => BankAccount::query()->where('active', true)->orderBy('name')->get(['id', 'name', 'bank_name', 'currency']),
        ]);
    }

    /** POST /hr/payroll/{run}/recalculate — rebuild draft payslips. */
    public function recalculate(PayrollRun $run, Request $request): RedirectResponse
    {
        $result = $this->service->calculate($run, $request->user());

        return back()->with('success', "Recalculated — net {$result['run']->total_net}.")
            ->with('warnings', $result['warnings']);
    }

    /** POST /hr/payroll/{run}/approve — Z-4 + GL accrual voucher. */
    public function approve(PayrollRun $run, Request $request): RedirectResponse
    {
        $run = $this->service->approve($run, $request->user());

        return back()->with('success', "Approved — accrual posted as {$run->journalEntry?->entry_number}.");
    }

    /** POST /hr/payroll/{run}/pay — bank settlement voucher. */
    public function pay(PayrollRun $run, Request $request): RedirectResponse
    {
        $data = $request->validate(['bank_account_id' => 'required|integer']);
        $run = $this->service->markPaid($run, (int) $data['bank_account_id'], $request->user());

        return back()->with('success', "Settled via {$run->bankAccount?->name} — JE {$run->paymentJournalEntry?->entry_number}.");
    }

    /** POST /hr/payroll/{run}/cancel — draft/calculated only, reason required. */
    public function cancel(PayrollRun $run, Request $request): RedirectResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:500']);
        $this->service->cancel($run, $data['reason'], $request->user());

        return redirect()->route('hr.payroll.index')->with('success', "Payroll {$run->run_number} cancelled.");
    }

    /** PUT /hr/payroll/profiles/{staff} — upsert a salary profile (P-2 fields). */
    public function saveProfile(Request $request, Staff $staff): RedirectResponse
    {
        $data = $request->validate([
            'salary_type' => 'required|in:monthly,hourly,contract',
            'base_salary' => 'required|numeric|min:0|max:999999999',
            'hourly_rate' => 'nullable|numeric|min:0|max:999999',
            'bank_name' => 'nullable|string|max:120',
            'bank_account_no' => 'nullable|string|max:60',
            'tax_pin' => 'nullable|string|max:30',
            'nssf_no' => 'nullable|string|max:30',
            'nhif_no' => 'nullable|string|max:30',
            'fixed_allowances' => 'nullable|array',
            'fixed_allowances.*.name' => 'required|string|max:80',
            'fixed_allowances.*.amount' => 'required|numeric|min:0',
            'fixed_deductions' => 'nullable|array',
            'fixed_deductions.*.name' => 'required|string|max:80',
            'fixed_deductions.*.amount' => 'required|numeric|min:0',
            'effective_from' => 'nullable|date',
            'active' => 'boolean',
        ]);

        $profile = StaffSalaryProfile::withoutGlobalScopes()
            ->where('company_id', $staff->company_id)->where('staff_id', $staff->id)->first();
        $old = $profile?->only(['salary_type', 'base_salary', 'hourly_rate', 'bank_name', 'active']) ?? [];

        // Blank sensitive fields mean "leave as stored" — never echo old
        // values back into the form, never wipe them accidentally (P-5).
        foreach (['bank_account_no', 'tax_pin', 'nssf_no', 'nhif_no'] as $secret) {
            if (blank($data[$secret] ?? null)) {
                unset($data[$secret]);
            }
        }

        if ($profile) {
            $profile->update($data);
        } else {
            $profile = StaffSalaryProfile::create($data + ['staff_id' => $staff->id, 'company_id' => $staff->company_id]);
        }

        AuditLogger::record($profile->wasRecentlyCreated ? 'create' : 'update', $profile,
            old: $old, new: $profile->only(['salary_type', 'base_salary', 'hourly_rate', 'bank_name', 'active']),
            module: 'hr', pageKey: 'B13.4', reason: "Salary profile saved for {$staff->name}", user: $request->user());

        return back()->with('success', "Salary profile saved for {$staff->name}.");
    }

    /** GET /hr/payroll/payslips/{payslip} — single payslip view (B13.4 or owner). */
    public function payslip(Payslip $payslip, Request $request): Response
    {
        $this->authorizePayslipView($payslip, $request);

        $payslip->load(['staff:id,code,name,designation_id,department_id', 'staff.department:id,name', 'run']);

        return Inertia::render('HR/Payroll/Payslip', [
            'payslip' => $payslip,
            'profile' => $payslip->staff?->salaryProfile ? [
                'bank_name' => $payslip->staff->salaryProfile->bank_name,
                'bank_account' => $payslip->staff->salaryProfile->maskedBankAccount(),
                'tax_pin' => $payslip->staff->salaryProfile->maskedTaxPin(),
            ] : null,
        ]);
    }

    /** GET /hr/payroll/payslips/{payslip}/print — printable slip; every
     *  print past the first renders a COPY watermark (F-9). */
    public function payslipPrint(Payslip $payslip, Request $request): Response
    {
        $this->authorizePayslipView($payslip, $request);

        $payslip->increment('printed_count');
        $payslip->load(['staff:id,code,name,designation_id,department_id', 'staff.department:id,name', 'run:id,run_number,period_month,company_id']);

        AuditLogger::record('export', $payslip, new: ['print' => $payslip->printed_count],
            module: 'hr', pageKey: 'B13.4', reason: "Payslip {$payslip->payslip_number} printed", user: $request->user());

        return Inertia::render('HR/Payroll/PayslipPrint', [
            'template' => \App\Models\PrintTemplate::forDoc('payslip')?->toDoc(),
            'payslip' => $payslip,
            'isCopy' => $payslip->printed_count > 1,
            'profile' => $payslip->staff?->salaryProfile ? [
                'bank_name' => $payslip->staff->salaryProfile->bank_name,
                'bank_account' => $payslip->staff->salaryProfile->maskedBankAccount(),
                'tax_pin' => $payslip->staff->salaryProfile->maskedTaxPin(),
            ] : null,
            'company' => \App\Models\Company::find($payslip->company_id)?->only('name', 'code'),
        ]);
    }

    /** GET /hr/payroll/{run}/bank-export — audited bank bulk-file CSV (P-6 note). */
    public function bankExport(PayrollRun $run, Request $request): StreamedResponse
    {
        $rows = $this->service->bankRows($run);

        AuditLogger::record('export', $run, new: ['rows' => count($rows)],
            module: 'hr', pageKey: 'B13.4', reason: "Payroll {$run->run_number} bank file exported", user: $request->user());

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Payslip', 'Staff code', 'Staff', 'Bank', 'Account', 'Net pay', 'Reference']);
            foreach ($rows as $r) {
                fputcsv($out, [$r['payslip_number'], $r['staff_code'], $r['staff_name'], $r['bank_name'], $r['account_number'], number_format($r['net_pay'], 2, '.', ''), $r['reference']]);
            }
            fclose($out);
        }, "payroll_{$run->run_number}_bank.csv", ['Content-Type' => 'text/csv', 'Cache-Control' => 'no-cache, no-store, must-revalidate']);
    }

    /** GET /hr/my-payslips — self-service: the caller's own slips only (P-1). */
    public function myPayslips(Request $request): Response
    {
        $staff = Staff::query()->where('user_id', $request->user()->id)->first();
        $slips = $staff
            ? Payslip::query()->where('staff_id', $staff->id)->whereIn('status', ['approved', 'paid'])
                ->with('run:id,period_month,run_number')->latest('id')->paginate(12)
            : collect();

        return Inertia::render('HR/MyPayslips', ['staff' => $staff, 'payslips' => $slips]);
    }

    protected function authorizePayslipView(Payslip $payslip, Request $request): void
    {
        if ($request->user()->hasPermission('B13.4', 'view') || $this->service->visibleToEmployee($payslip, $request->user())) {
            return;
        }
        AuditLogger::record('denied', $payslip, module: 'hr', pageKey: 'B13.4',
            reason: 'Payslip view without B13.4 or ownership', user: $request->user());
        abort(403);
    }
}
