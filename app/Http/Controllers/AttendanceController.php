<?php

namespace App\Http\Controllers;

use App\Models\AttendanceRecord;
use App\Models\Department;
use App\Models\Staff;
use App\Services\AttendanceService;
use App\Services\AuditLogger;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** B13.1 — Attendance register. Rules live in AttendanceService (K-4);
 *  route-bound records resolve through tenant scopes (foreign = 404). */
class AttendanceController extends Controller
{
    public function __construct(private readonly AttendanceService $service) {}

    /** GET /hr/attendance — daily sheet + monthly register tabs. */
    public function index(Request $request): Response
    {
        $date = $this->date($request->query('date')) ?? now()->toDateString();
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('month')) ? $request->query('month') : now()->format('Y-m');
        $departmentId = $request->integer('department_id') ?: null;

        return Inertia::render('HR/Attendance/Index', [
            'date' => $date,
            'month' => $month,
            'departmentId' => $departmentId,
            'departments' => Department::query()->forBranch(TenantContext::branchId())->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'sheet' => $this->service->dailySheet($departmentId, $date),
            'register' => $this->service->monthlyRegister($departmentId, $month),
        ]);
    }

    /** POST /hr/attendance/clock — {staff_id, direction: in|out, at?} */
    public function clock(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'staff_id' => 'required|integer',
            'direction' => 'required|in:in,out',
            'at' => 'nullable|date',
        ]);

        $staff = Staff::query()->find($data['staff_id']);
        if (! $staff) {
            return back()->withErrors(['staff_id' => 'Unknown staff member.']);
        }

        $result = $this->service->clock(
            $staff, $data['direction'], $request->user(),
            isset($data['at']) ? Carbon::parse($data['at']) : null
        );

        return back()->with('success', $result['message']);
    }

    /** POST /hr/attendance/sheet — supervisor bulk rows for a date. */
    public function sheet(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'date' => 'required|date',
            'entries' => 'required|array|min:1|max:1000',
            'entries.*.staff_id' => 'required|integer',
            'entries.*.status' => 'required|string',
            'entries.*.clock_in_at' => 'nullable|date',
            'entries.*.clock_out_at' => 'nullable|date',
            'entries.*.notes' => 'nullable|string|max:500',
        ]);

        $result = $this->service->bulkSheet($data['date'], $data['entries'], $request->user());

        return back()->with('success', "Attendance sheet saved — {$result['saved']} row(s).");
    }

    /** PUT /hr/attendance/{record} — correction with mandatory reason. */
    public function update(Request $request, AttendanceRecord $record): RedirectResponse
    {
        $data = $request->validate([
            'status' => 'nullable|string',
            'clock_in_at' => 'nullable|date',
            'clock_out_at' => 'nullable|date',
            'notes' => 'nullable|string|max:500',
            'reason' => 'required|string|max:500',
        ]);

        $this->service->correct($record, $data, $data['reason'], $request->user());

        return back()->with('success', 'Attendance corrected.');
    }

    /** POST /hr/attendance/verify — freeze a date or YYYY-MM month. */
    public function verify(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'period' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])(-(0[1-9]|[12]\d|3[01]))?$/'],
        ]);

        $result = $this->service->verify($data['period'], $request->user());

        return back()->with('success', "Verified {$result['verified']} record(s) — locked for payroll.");
    }

    /** POST /hr/attendance/close-day — stamp absences + leave for a date. */
    public function closeDay(Request $request): RedirectResponse
    {
        $data = $request->validate(['date' => 'required|date']);
        $result = $this->service->closeDay($data['date'], $request->user());

        return back()->with('success', "Day closed — {$result['absent']} absent, {$result['on_leave']} on leave (of {$result['expected']} rostered).");
    }

    /** GET /hr/attendance-export — audited CSV for a YYYY-MM month (S-16). */
    public function export(Request $request): StreamedResponse
    {
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('month')) ? $request->query('month') : now()->format('Y-m');
        [$from, $to] = [Carbon::parse($month.'-01')->toDateString(), Carbon::parse($month.'-01')->endOfMonth()->toDateString()];

        AuditLogger::record('export', null, new: ['month' => $month],
            module: 'hr', pageKey: 'B13.1', reason: "Attendance CSV exported ({$month})", user: $request->user());

        $records = AttendanceRecord::whereBetween('attendance_date', [$from, $to])
            ->with('staff:id,code,name')->orderBy('attendance_date')->orderBy('staff_id')->cursor();

        return response()->streamDownload(function () use ($records) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Date', 'Staff code', 'Staff', 'Status', 'In', 'Out', 'Late (min)', 'Overtime (min)', 'Worked (min)', 'Verified', 'Notes']);
            foreach ($records as $r) {
                fputcsv($out, [
                    $r->attendance_date->toDateString(), $r->staff?->code, $r->staff?->name, $r->status,
                    $r->clock_in_at?->format('Y-m-d H:i'), $r->clock_out_at?->format('Y-m-d H:i'),
                    $r->late_minutes, $r->overtime_minutes, $r->worked_minutes,
                    $r->isVerified() ? 'yes' : 'no', $r->notes,
                ]);
            }
            fclose($out);
        }, "attendance_{$month}.csv", ['Content-Type' => 'text/csv', 'Cache-Control' => 'no-cache, no-store, must-revalidate']);
    }

    protected function date($v): ?string
    {
        try {
            return $v ? Carbon::parse($v)->toDateString() : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
