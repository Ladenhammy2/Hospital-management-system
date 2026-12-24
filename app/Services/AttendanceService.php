<?php

namespace App\Services;

use App\Models\AttendanceRecord;
use App\Models\Department;
use App\Models\DutyRosterShift;
use App\Models\LeaveRequest;
use App\Models\ShiftDefinition;
use App\Models\Staff;
use App\Models\User;
use App\Scopes\BranchScope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * B13.1 — Attendance rules (K-4: every caller goes through here).
 *
 * - One record per staff per day (DB-unique). Clock-in resolves the
 *   rostered shift from PUBLISHED rosters only (B13.3) and any approved
 *   leave (B13.2); late / overtime / worked minutes are computed
 *   against the shift definition — never trusted from the client (V-9).
 *   Overnight shifts roll the end time to the next day.
 * - Presence wins over leave: a staff member who clocks in on approved
 *   leave is marked present/late, keeping leave_request_id as evidence.
 * - closeDay stamps 'absent' for rostered staff with no punches and
 *   'on_leave' for approved leave — payroll's unpaid-day source.
 * - Corrections need a reason and are audited; VERIFIED rows are locked
 *   (the month-end freeze payroll reads, F-1 spirit). Payroll inputs
 *   read verified rows only.
 */
class AttendanceService
{
    /**
     * Clock a staff member in or out.
     *
     * @return array{record: AttendanceRecord, message: string}
     */
    public function clock(Staff $staff, string $direction, User $actor, ?Carbon $at = null): array
    {
        $at ??= now();
        if (! in_array($direction, ['in', 'out'], true)) {
            throw ValidationException::withMessages(['direction' => 'Direction must be "in" or "out".']);
        }
        $this->assertClockable($staff);

        return DB::transaction(function () use ($staff, $direction, $at, $actor) {
            $record = AttendanceRecord::where('staff_id', $staff->id)
                ->whereDate('attendance_date', $at->toDateString())
                ->lockForUpdate()->first();

            // Overnight shifts: an out-punch on the next calendar day pairs
            // with yesterday's still-open record instead of today's row.
            if ($direction === 'out' && (! $record || ! $record->clock_in_at || $record->clock_out_at)) {
                $record = AttendanceRecord::where('staff_id', $staff->id)
                    ->whereDate('attendance_date', $at->copy()->subDay()->toDateString())
                    ->whereNotNull('clock_in_at')->whereNull('clock_out_at')
                    ->lockForUpdate()->first() ?? $record;
            }

            if ($direction === 'in') {
                if ($record?->clock_in_at) {
                    throw ValidationException::withMessages(['staff_id' => "{$staff->name} is already clocked in for {$at->toDateString()}."]);
                }
                $record ??= $this->newRecord($staff, $at->toDateString());
                $record->clock_in_at = $at;
                $this->derive($record);
                $record->save();

                AuditLogger::record($record->wasRecentlyCreated ? 'create' : 'update', $record,
                    new: ['clock_in' => $at->toDateTimeString(), 'status' => $record->status,
                        'late_minutes' => $record->late_minutes],
                    module: 'hr', pageKey: 'B13.1', reason: "Clock-in {$staff->name}", user: $actor);

                return ['record' => $record->fresh(), 'message' => "{$staff->name} clocked in".($record->status === 'late' ? " ({$record->late_minutes}m late)" : '').'.'];
            }

            // Clock-out needs an open punch.
            if (! $record?->clock_in_at) {
                throw ValidationException::withMessages(['staff_id' => "{$staff->name} has no clock-in for {$at->toDateString()}."]);
            }
            if ($record->clock_out_at) {
                throw ValidationException::withMessages(['staff_id' => "{$staff->name} is already clocked out for {$at->toDateString()}."]);
            }
            if ($record->isVerified()) {
                throw ValidationException::withMessages(['staff_id' => 'Record is verified — the month is locked for payroll.']);
            }
            if ($at->lt($record->clock_in_at)) {
                throw ValidationException::withMessages(['clock_out_at' => 'Clock-out cannot precede clock-in.']);
            }

            $record->clock_out_at = $at;
            $this->derive($record);
            $record->save();

            AuditLogger::record('update', $record, new: [
                'clock_out' => $at->toDateTimeString(), 'worked' => $record->worked_minutes,
                'overtime' => $record->overtime_minutes, 'status' => $record->status,
            ], module: 'hr', pageKey: 'B13.1', reason: "Clock-out {$staff->name}", user: $actor);

            return ['record' => $record->fresh(), 'message' => "{$staff->name} clocked out ({$record->worked_minutes}m worked".($record->overtime_minutes ? ", {$record->overtime_minutes}m OT" : '').').'];
        });
    }

    /**
     * Supervisor bulk sheet — apply explicit statuses/times for a date.
     *
     * @param  array<int, array{staff_id:int, status:string, clock_in_at?:string, clock_out_at?:string, notes?:string}>  $entries
     * @return array{saved:int}
     */
    public function bulkSheet(string $date, array $entries, User $actor): array
    {
        if (empty($entries)) {
            throw ValidationException::withMessages(['entries' => 'Nothing to save.']);
        }
        $date = Carbon::parse($date)->toDateString();

        return DB::transaction(function () use ($date, $entries, $actor) {
            $saved = 0;
            $errors = [];
            $staffIds = collect($entries)->pluck('staff_id')->map(fn ($v) => (int) $v)->unique();
            $staff = Staff::whereIn('id', $staffIds)->get()->keyBy('id');
            $locked = AttendanceRecord::where('verification_status', 'verified')
                ->whereIn('staff_id', $staffIds)->whereDate('attendance_date', $date)->pluck('staff_id');

            foreach ($entries as $i => $entry) {
                $sid = (int) ($entry['staff_id'] ?? 0);
                $person = $staff->get($sid);
                if (! $person) {
                    $errors["entries.{$i}.staff_id"] = 'Unknown staff member (S-7).';

                    continue;
                }
                if ($locked->contains($sid)) {
                    $errors["entries.{$i}.staff_id"] = "{$person->name}'s record is verified — locked.";
                    continue;
                }
                $status = (string) ($entry['status'] ?? '');
                if (! in_array($status, AttendanceRecord::STATUSES, true)) {
                    $errors["entries.{$i}.status"] = 'Invalid status.';

                    continue;
                }

                $record = AttendanceRecord::firstOrNew(['staff_id' => $sid, 'attendance_date' => $date]);
                if (! $record->exists) {
                    $this->attachContext($record, $person, $date);
                }
                $record->status = $status;
                $record->clock_in_at = ! empty($entry['clock_in_at']) ? Carbon::parse($entry['clock_in_at']) : $record->clock_in_at;
                $record->clock_out_at = ! empty($entry['clock_out_at']) ? Carbon::parse($entry['clock_out_at']) : $record->clock_out_at;
                if ($record->clock_in_at && $record->clock_out_at && $record->clock_out_at->lt($record->clock_in_at)) {
                    $errors["entries.{$i}.clock_out_at"] = 'Clock-out cannot precede clock-in.';

                    continue;
                }
                $record->notes = $entry['notes'] ?? $record->notes;
                if ($status === 'on_leave') {
                    $record->leave_request_id ??= $this->approvedLeave($person->id, $date)?->id;
                }
                $this->derive($record, keepStatus: true);
                $record->save();
                $saved++;
            }

            if ($errors) {
                throw ValidationException::withMessages($errors);
            }

            AuditLogger::record('update', null, new: ['date' => $date, 'rows' => $saved],
                module: 'hr', pageKey: 'B13.1', reason: "Attendance sheet saved for {$date} ({$saved} rows)", user: $actor);

            return ['saved' => $saved];
        });
    }

    /**
     * Correct a record — times/status/notes, reason mandatory (U-2).
     * Verified records are locked (F-1 spirit: verification is the
     * month-end freeze payroll reads).
     */
    public function correct(AttendanceRecord $record, array $data, string $reason, User $actor): AttendanceRecord
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A reason is required to correct attendance.']);
        }

        return DB::transaction(function () use ($record, $data, $reason, $actor) {
            $record = AttendanceRecord::whereKey($record->id)->lockForUpdate()->firstOrFail();
            if ($record->isVerified()) {
                throw ValidationException::withMessages(['record' => 'Record is verified — the month is locked for payroll.']);
            }

            $old = $record->only(['status', 'clock_in_at', 'clock_out_at', 'late_minutes', 'overtime_minutes', 'worked_minutes', 'notes']);

            if (array_key_exists('status', $data)) {
                if (! in_array($data['status'], AttendanceRecord::STATUSES, true)) {
                    throw ValidationException::withMessages(['status' => 'Invalid status.']);
                }
                $record->status = $data['status'];
            }
            if (array_key_exists('clock_in_at', $data)) {
                $record->clock_in_at = $data['clock_in_at'] ? Carbon::parse($data['clock_in_at']) : null;
            }
            if (array_key_exists('clock_out_at', $data)) {
                $record->clock_out_at = $data['clock_out_at'] ? Carbon::parse($data['clock_out_at']) : null;
            }
            if ($record->clock_in_at && $record->clock_out_at && $record->clock_out_at->lt($record->clock_in_at)) {
                throw ValidationException::withMessages(['clock_out_at' => 'Clock-out cannot precede clock-in.']);
            }
            if (array_key_exists('notes', $data)) {
                $record->notes = $data['notes'];
            }

            $this->derive($record, keepStatus: array_key_exists('status', $data));
            $record->save();

            AuditLogger::record('update', $record, old: $old,
                new: $record->only(['status', 'clock_in_at', 'clock_out_at', 'late_minutes', 'overtime_minutes', 'worked_minutes', 'notes']),
                module: 'hr', pageKey: 'B13.1', reason: "Attendance corrected: {$reason}", user: $actor);

            return $record->fresh();
        });
    }

    /**
     * Stamp 'absent' on rostered staff with no punches and 'on_leave'
     * on approved leave for the date. Idempotent — existing records
     * (real punches) are never overwritten.
     */
    public function closeDay(string $date, User $actor): array
    {
        $date = Carbon::parse($date)->toDateString();
        $branchId = \App\Support\TenantContext::branchId();

        return DB::transaction(function () use ($date, $branchId, $actor) {
            $expected = $this->expectedStaff($branchId, $date);
            $existing = AttendanceRecord::whereDate('attendance_date', $date)
                ->whereIn('staff_id', $expected->pluck('id'))->get()->keyBy('staff_id');

            $absent = 0;
            $onLeave = 0;
            foreach ($expected as $rosterShift) {
                if ($existing->has($rosterShift->staff_id)) {
                    continue; // real punches or supervisor marks win
                }
                $leave = $this->approvedLeave($rosterShift->staff_id, $date);
                $record = new AttendanceRecord([
                    'staff_id' => $rosterShift->staff_id,
                    'attendance_date' => $date,
                    'shift_definition_id' => $rosterShift->shift_definition_id,
                    'duty_roster_shift_id' => $rosterShift->id,
                    'leave_request_id' => $leave?->id,
                    'status' => $leave ? 'on_leave' : 'absent',
                ]);
                $record->branch_id = $branchId;
                $record->save();
                $leave ? $onLeave++ : $absent++;
            }

            AuditLogger::record('create', null, new: ['date' => $date, 'absent' => $absent, 'on_leave' => $onLeave],
                module: 'hr', pageKey: 'B13.1', reason: "Day {$date} closed: {$absent} absent, {$onLeave} on leave", user: $actor);

            return ['absent' => $absent, 'on_leave' => $onLeave, 'expected' => $expected->count()];
        });
    }

    /** Verify all pending records for a date or YYYY-MM month — the
     *  month-end freeze payroll reads (verified rows only). */
    public function verify(string $period, User $actor): array
    {
        // Strict shape before parsing — Carbon happily rolls 2027-13-99
        // into a real date, which would verify the WRONG period.
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])(-(0[1-9]|[12]\d|3[01]))?$/', $period)) {
            throw ValidationException::withMessages(['period' => 'Period must be YYYY-MM or YYYY-MM-DD.']);
        }

        [$from, $to] = strlen($period) === 7
            ? [Carbon::parse($period.'-01')->toDateString(), Carbon::parse($period.'-01')->endOfMonth()->toDateString()]
            : [$period, $period];

        $count = DB::transaction(function () use ($from, $to, $actor) {
            $count = AttendanceRecord::where('verification_status', 'pending')
                ->whereBetween('attendance_date', [$from, $to])
                ->update([
                    'verification_status' => 'verified',
                    'verified_by' => $actor->id,
                    'verified_at' => now(),
                    'updated_by' => $actor->id,
                ]);

            AuditLogger::record('update', null, new: ['from' => $from, 'to' => $to, 'verified' => $count],
                module: 'hr', pageKey: 'B13.1', reason: "Attendance verified {$from} → {$to} ({$count} rows)", user: $actor);

            return $count;
        });

        return ['verified' => $count, 'from' => $from, 'to' => $to];
    }

    /**
     * Daily sheet rows: every rostered staff member for the branch+date
     * plus anyone with an existing record — with shift, record and
     * leave context attached.
     */
    public function dailySheet(?int $departmentId, string $date): Collection
    {
        $branchId = \App\Support\TenantContext::branchId();
        $rosterShifts = $this->expectedStaff($branchId, $date, $departmentId);
        $records = AttendanceRecord::whereDate('attendance_date', $date)
            ->with(['staff:id,code,name,department_id', 'shiftDefinition:id,code,name,colour'])
            ->when($departmentId, fn ($q) => $q->whereHas('staff', fn ($s) => $s->where('department_id', $departmentId)))
            ->get()->keyBy('staff_id');

        $staffIds = $rosterShifts->pluck('staff_id')->merge($records->keys())->unique();
        $staff = Staff::whereIn('id', $staffIds)->with('department:id,name')->get()->keyBy('id');
        $leaves = LeaveRequest::withoutGlobalScope(BranchScope::class)
            ->whereIn('staff_id', $staffIds)->where('status', 'approved')->overlapping($date, $date)
            ->with('leaveType:id,name')->get()->keyBy('staff_id');

        return $staff->sortBy('name')->values()->map(function (Staff $s) use ($rosterShifts, $records, $leaves) {
            $shift = $rosterShifts->firstWhere('staff_id', $s->id);
            $record = $records->get($s->id);
            $leave = $leaves->get($s->id);

            return [
                'staff_id' => $s->id,
                'code' => $s->code,
                'name' => $s->name,
                'department' => $s->department?->name,
                'rostered' => $shift ? ['code' => $shift->shiftDefinition?->code, 'name' => $shift->shiftDefinition?->name, 'colour' => $shift->shiftDefinition?->colour] : null,
                'record' => $record ? [
                    'id' => $record->id,
                    'status' => $record->status,
                    'clock_in' => $record->clock_in_at?->toIso8601String(),
                    'clock_out' => $record->clock_out_at?->toIso8601String(),
                    'late_minutes' => $record->late_minutes,
                    'overtime_minutes' => $record->overtime_minutes,
                    'worked_minutes' => $record->worked_minutes,
                    'verified' => $record->isVerified(),
                    'notes' => $record->notes,
                ] : null,
                'leave' => $leave ? $leave->leaveType?->name : null,
            ];
        });
    }

    /** Monthly register: staff × day status cells + totals. */
    public function monthlyRegister(?int $departmentId, string $month): array
    {
        [$from, $to] = [Carbon::parse($month.'-01')->toDateString(), Carbon::parse($month.'-01')->endOfMonth()->toDateString()];

        $records = AttendanceRecord::whereBetween('attendance_date', [$from, $to])
            ->when($departmentId, fn ($q) => $q->whereHas('staff', fn ($s) => $s->where('department_id', $departmentId)))
            ->with('staff:id,code,name')
            ->get();

        $staffRows = $records->groupBy('staff_id')->map(function (Collection $rows) {
            $s = $rows->first()->staff;

            return [
                'staff_id' => $s?->id,
                'code' => $s?->code,
                'name' => $s?->name,
                'cells' => $rows->keyBy(fn ($r) => $r->attendance_date->toDateString())
                    ->map(fn ($r) => ['status' => $r->status, 'late' => $r->late_minutes, 'ot' => $r->overtime_minutes])->all(),
                'totals' => [
                    'worked' => $rows->whereIn('status', ['present', 'late', 'half_day'])->count(),
                    'absent' => $rows->where('status', 'absent')->count(),
                    'leave' => $rows->where('status', 'on_leave')->count(),
                    'late_min' => (int) $rows->sum('late_minutes'),
                    'ot_min' => (int) $rows->sum('overtime_minutes'),
                    'unverified' => $rows->where('verification_status', 'pending')->count(),
                ],
            ];
        })->sortBy('name')->values()->all();

        return [
            'days' => collect(Carbon::parse($from)->daysUntil(Carbon::parse($to)->addDay()))
                ->filter(fn (Carbon $d) => $d->toDateString() <= $to)
                ->map(fn (Carbon $d) => ['date' => $d->toDateString(), 'day' => $d->day, 'weekend' => $d->isWeekend()])->all(),
            'staff' => $staffRows,
            'stats' => [
                'records' => $records->count(),
                'absent' => $records->where('status', 'absent')->count(),
                'on_leave' => $records->where('status', 'on_leave')->count(),
                'unverified' => $records->where('verification_status', 'pending')->count(),
            ],
        ];
    }

    /**
     * Payroll feed (verified rows only — the month-end freeze).
     *
     * @return array{days_worked:float,days_absent:float,days_leave:float,overtime_minutes:int,late_minutes:int}
     */
    public function payrollInputs(int $staffId, string $from, string $to): array
    {
        $rows = AttendanceRecord::withoutGlobalScope(BranchScope::class)
            ->where('staff_id', $staffId)->where('verification_status', 'verified')
            ->whereBetween('attendance_date', [$from, $to])
            ->get(['status', 'late_minutes', 'overtime_minutes', 'worked_minutes']);

        return [
            'days_worked' => (float) $rows->whereIn('status', ['present', 'late', 'half_day'])->count(),
            'days_absent' => (float) $rows->where('status', 'absent')->count(),
            'days_leave' => (float) $rows->where('status', 'on_leave')->count(),
            'overtime_minutes' => (int) $rows->sum('overtime_minutes'),
            'late_minutes' => (int) $rows->sum('late_minutes'),
            'worked_minutes' => (int) $rows->sum('worked_minutes'),
        ];
    }

    /** Rostered staff for a branch+date on published rosters. */
    protected function expectedStaff(?int $branchId, string $date, ?int $departmentId = null): Collection
    {
        return DutyRosterShift::query()
            ->whereHas('roster', fn ($q) => $q->where('status', 'published')
                ->when($branchId, fn ($b) => $b->where('branch_id', $branchId))
                ->when($departmentId, fn ($d) => $d->where('department_id', $departmentId)))
            ->whereDate('shift_date', $date)
            ->with('shiftDefinition:id,code,name,colour,start_time,end_time')
            ->get();
    }

    protected function newRecord(Staff $staff, string $date): AttendanceRecord
    {
        $record = new AttendanceRecord(['staff_id' => $staff->id, 'attendance_date' => $date]);
        $this->attachContext($record, $staff, $date);

        return $record;
    }

    /** Attach rostered shift + approved leave context (published rosters only). */
    protected function attachContext(AttendanceRecord $record, Staff $staff, string $date): void
    {
        $rosterShift = $this->expectedStaff(\App\Support\TenantContext::branchId(), $date)
            ->firstWhere('staff_id', $staff->id);
        if ($rosterShift) {
            $record->duty_roster_shift_id = $rosterShift->id;
            $record->shift_definition_id = $rosterShift->shift_definition_id;
            $record->branch_id = $rosterShift->roster->branch_id ?? \App\Support\TenantContext::branchId();
        }
        $record->leave_request_id = $this->approvedLeave($staff->id, $date)?->id;
    }

    protected function approvedLeave(int $staffId, string $date): ?LeaveRequest
    {
        return LeaveRequest::withoutGlobalScope(BranchScope::class)
            ->where('staff_id', $staffId)->where('status', 'approved')->overlapping($date, $date)
            ->with('leaveType:id,name')->first();
    }

    protected function assertClockable(Staff $staff): void
    {
        if (! $staff->active || in_array($staff->employment_status, ['exited', 'suspended'], true)) {
            throw ValidationException::withMessages(['staff_id' => "{$staff->name} is {$staff->employment_status} — cannot clock."]);
        }
    }

    /**
     * Recompute late / overtime / worked minutes and derive status from
     * punches when the status wasn't set explicitly.
     */
    protected function derive(AttendanceRecord $record, bool $keepStatus = false): void
    {
        $def = $record->shift_definition_id ? ShiftDefinition::find($record->shift_definition_id) : null;
        $date = $record->attendance_date instanceof Carbon ? $record->attendance_date->toDateString() : (string) $record->attendance_date;

        $record->late_minutes = 0;
        $record->overtime_minutes = 0;
        $record->worked_minutes = 0;

        if ($record->clock_in_at && $record->clock_out_at) {
            $record->worked_minutes = max(0, $record->clock_in_at->diffInMinutes($record->clock_out_at)
                - (int) ($def?->break_minutes ?? 0));
        }
        if ($def && $record->clock_in_at) {
            $start = Carbon::parse("{$date} {$def->start_time}");
            $record->late_minutes = (int) max(0, $start->diffInMinutes($record->clock_in_at, false));
        }
        if ($def && $record->clock_out_at) {
            $end = Carbon::parse("{$date} {$def->end_time}");
            if ($def->crossesMidnight()) {
                $end = $end->addDay();
            }
            $record->overtime_minutes = (int) max(0, $end->diffInMinutes($record->clock_out_at, false));
        }

        if (! $keepStatus && $record->clock_in_at) {
            // No punch → leave the supervisor-set status alone (absent /
            // on_leave / rest_day); presence derives from punches.
            $record->status = $record->late_minutes > 0 ? 'late' : 'present';
            if ($record->clock_out_at && $def) {
                $shiftMinutes = $this->shiftMinutes($def);
                if ($shiftMinutes && $record->worked_minutes < intdiv($shiftMinutes, 2)) {
                    $record->status = 'half_day';
                }
            }
        }
    }

    protected function shiftMinutes(ShiftDefinition $def): int
    {
        $start = Carbon::parse($def->start_time);
        $end = Carbon::parse($def->end_time);
        if ($def->crossesMidnight()) {
            $end->addDay();
        }

        return (int) $start->diffInMinutes($end);
    }
}
