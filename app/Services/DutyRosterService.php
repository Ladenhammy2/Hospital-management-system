<?php

namespace App\Services;

use App\Models\AttendanceRecord;
use App\Models\Department;
use App\Models\DutyRoster;
use App\Models\DutyRosterShift;
use App\Models\Holiday;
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
 * B13.3 — Duty roster rules (K-4: every caller goes through here).
 *
 * - One live (draft|published) roster per branch + department + month.
 * - Shifts are edited only while the roster is a draft; a cleared cell
 *   deletes the draft row (drafts are a working plan, not a ledger).
 * - Staff must be company staff, active, not exited/suspended, and
 *   allowed at the roster's branch (empty facility list = all sites).
 * - Clash guard: a staff member can't hold two live shifts on the same
 *   date across ANY roster of the company (double-booking).
 * - Leave guard: APPROVED leave on the date refuses the assignment;
 *   PENDING leave is allowed but surfaced as a warning. Publish
 *   re-checks approved leave (it may have been approved since).
 * - Published rosters feed B13.1 attendance; reopening is refused once
 *   any attendance record references one of its shifts.
 */
class DutyRosterService
{
    public const LIVE = ['draft', 'published'];

    public const BLOCKED_STAFF_STATUSES = ['exited', 'suspended'];

    public function createRoster(int $departmentId, string $periodMonth, ?string $title, ?string $notes, User $actor): DutyRoster
    {
        $this->assertMonth($periodMonth);

        $department = Department::query()->forBranch(\App\Support\TenantContext::branchId())
            ->where('active', true)->find($departmentId);
        if (! $department) {
            throw ValidationException::withMessages(['department_id' => 'Unknown department for this facility.']);
        }

        return DB::transaction(function () use ($department, $periodMonth, $title, $notes, $actor) {
            // Serialize concurrent creators for the same slot (V-9).
            $clash = DutyRoster::where('department_id', $department->id)
                ->where('period_month', $periodMonth)
                ->whereIn('status', self::LIVE)
                ->lockForUpdate()->exists();
            if ($clash) {
                throw ValidationException::withMessages([
                    'period_month' => "{$department->name} already has a live roster for {$periodMonth}.",
                ]);
            }

            $roster = DutyRoster::create([
                'department_id' => $department->id,
                'period_month' => $periodMonth,
                'title' => trim((string) $title) ?: "{$department->name} — ".Carbon::parse($periodMonth.'-01')->format('M Y'),
                'notes' => $notes,
                'status' => 'draft',
            ]);

            AuditLogger::record('create', $roster, new: [
                'department' => $department->name, 'period' => $periodMonth, 'status' => 'draft',
            ], module: 'hr', pageKey: 'B13.3', reason: "Roster created for {$periodMonth}", user: $actor);

            return $roster;
        });
    }

    /**
     * Save a batch of cell edits on a draft roster.
     *
     * @param  array<int, array{staff_id:int, date:string, shift_definition_id:?int}>  $entries
     * @return array{saved:int, cleared:int, warnings:array<int,string>}
     */
    public function assignShifts(DutyRoster $roster, array $entries, User $actor): array
    {
        if (empty($entries)) {
            throw ValidationException::withMessages(['entries' => 'Nothing to save.']);
        }

        return DB::transaction(function () use ($roster, $entries, $actor) {
            $roster = DutyRoster::whereKey($roster->id)->lockForUpdate()->firstOrFail();
            if (! $roster->isDraft()) {
                throw ValidationException::withMessages(['roster' => 'Only a draft roster can be edited — reopen it first.']);
            }

            [$monthStart, $monthEnd] = $this->monthBounds($roster->period_month);

            $staffIds = collect($entries)->pluck('staff_id')->map(fn ($v) => (int) $v)->unique()->values();
            $staff = Staff::query()->whereIn('id', $staffIds)->with('facilities:id')->get()->keyBy('id');

            $shiftIds = collect($entries)->pluck('shift_definition_id')->filter()->map(fn ($v) => (int) $v)->unique();
            $shiftDefs = ShiftDefinition::query()->forBranch($roster->branch_id)->where('active', true)
                ->whereIn('id', $shiftIds)->get()->keyBy('id');

            $errors = [];
            $warnings = [];
            $saved = 0;
            $cleared = 0;

            foreach ($entries as $i => $entry) {
                $sid = (int) ($entry['staff_id'] ?? 0);
                $date = (string) ($entry['date'] ?? '');
                $defId = isset($entry['shift_definition_id']) && $entry['shift_definition_id'] !== '' && $entry['shift_definition_id'] !== null
                    ? (int) $entry['shift_definition_id'] : null;

                $person = $staff->get($sid);
                if (! $person) {
                    $errors["entries.{$i}.staff_id"] = 'Unknown staff member (S-7).';

                    continue;
                }
                try {
                    $day = Carbon::parse($date)->toDateString();
                } catch (\Throwable) {
                    $errors["entries.{$i}.date"] = 'Invalid date.';

                    continue;
                }
                if ($day < $monthStart || $day > $monthEnd) {
                    $errors["entries.{$i}.date"] = "{$day} is outside {$roster->period_month}.";

                    continue;
                }

                // Clear the cell.
                if ($defId === null) {
                    $cleared += DutyRosterShift::where('duty_roster_id', $roster->id)
                        ->where('staff_id', $sid)->whereDate('shift_date', $day)->delete();

                    continue;
                }

                if (! $shiftDefs->has($defId)) {
                    $errors["entries.{$i}.shift_definition_id"] = 'Unknown or inactive shift for this facility.';

                    continue;
                }
                if (! $person->active || in_array($person->employment_status, self::BLOCKED_STAFF_STATUSES, true)) {
                    $errors["entries.{$i}.staff_id"] = "{$person->name} is {$person->employment_status} — cannot be rostered.";

                    continue;
                }
                if ($person->facilities->isNotEmpty() && ! $person->facilities->contains('id', $roster->branch_id)) {
                    $errors["entries.{$i}.staff_id"] = "{$person->name} is not assigned to this facility.";

                    continue;
                }

                $other = $this->liveShiftElsewhere($sid, $day, $roster->id);
                if ($other) {
                    $errors["entries.{$i}.staff_id"] = "{$person->name} already holds a shift on {$day} in “{$other}” (double-booking).";

                    continue;
                }

                $leave = $this->leaveOn($sid, $day);
                if ($leave?->isApproved()) {
                    $errors["entries.{$i}.staff_id"] = "{$person->name} is on approved leave on {$day}.";

                    continue;
                }
                if ($leave?->isPending()) {
                    $warnings[] = "{$person->name} has a pending leave request covering {$day}.";
                }

                DutyRosterShift::updateOrCreate(
                    ['duty_roster_id' => $roster->id, 'staff_id' => $sid, 'shift_date' => $day],
                    ['shift_definition_id' => $defId, 'notes' => $entry['notes'] ?? null],
                );
                $saved++;
            }

            if ($errors) {
                throw ValidationException::withMessages($errors); // whole batch rolls back
            }

            AuditLogger::record('update', $roster, new: [
                'saved' => $saved, 'cleared' => $cleared, 'warnings' => count($warnings),
            ], module: 'hr', pageKey: 'B13.3', reason: "Roster cells updated ({$saved} saved, {$cleared} cleared)", user: $actor);

            return ['saved' => $saved, 'cleared' => $cleared, 'warnings' => array_values(array_unique($warnings))];
        });
    }

    public function publish(DutyRoster $roster, User $actor): DutyRoster
    {
        return DB::transaction(function () use ($roster, $actor) {
            $roster = DutyRoster::whereKey($roster->id)->lockForUpdate()->firstOrFail();
            if (! $roster->isDraft()) {
                throw ValidationException::withMessages(['roster' => 'Only a draft roster can be published.']);
            }
            $shifts = $roster->shifts()->with('staff:id,name')->get();
            if ($shifts->isEmpty()) {
                throw ValidationException::withMessages(['roster' => 'Add at least one shift before publishing.']);
            }

            // Leave may have been approved since the cell was filled.
            $conflicts = $shifts->filter(fn (DutyRosterShift $s) => $this->leaveOn($s->staff_id, $s->shift_date->toDateString())?->isApproved())
                ->map(fn (DutyRosterShift $s) => "{$s->staff?->name} on {$s->shift_date->toDateString()}");
            if ($conflicts->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'roster' => 'Approved leave clashes with rostered shifts: '.$conflicts->take(5)->implode('; ')
                        .($conflicts->count() > 5 ? '…' : '').'. Clear those cells first.',
                ]);
            }

            $roster->forceFill(['status' => 'published', 'published_by' => $actor->id, 'published_at' => now()])->save();

            AuditLogger::record('update', $roster, old: ['status' => 'draft'], new: [
                'status' => 'published', 'shifts' => $shifts->count(),
            ], module: 'hr', pageKey: 'B13.3', reason: 'Roster published', user: $actor);

            return $roster->fresh();
        });
    }

    /** Published → draft for corrections. Mandatory reason (U-2); refused
     *  once attendance has been recorded against any of its shifts. */
    public function reopen(DutyRoster $roster, string $reason, User $actor): DutyRoster
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A reason is required to reopen a published roster.']);
        }

        return DB::transaction(function () use ($roster, $reason, $actor) {
            $roster = DutyRoster::whereKey($roster->id)->lockForUpdate()->firstOrFail();
            if (! $roster->isPublished()) {
                throw ValidationException::withMessages(['roster' => 'Only a published roster can be reopened.']);
            }
            $used = AttendanceRecord::withoutGlobalScopes()
                ->whereIn('duty_roster_shift_id', DutyRosterShift::withoutGlobalScopes()
                    ->where('duty_roster_id', $roster->id)->select('id'))
                ->exists();
            if ($used) {
                throw ValidationException::withMessages([
                    'roster' => 'Attendance has already been recorded against this roster — it can no longer be reopened.',
                ]);
            }

            $roster->forceFill(['status' => 'draft', 'published_by' => null, 'published_at' => null])->save();

            AuditLogger::record('update', $roster, old: ['status' => 'published'], new: ['status' => 'draft'],
                module: 'hr', pageKey: 'B13.3', reason: "Roster reopened: {$reason}", user: $actor);

            return $roster->fresh();
        });
    }

    /** Published → archived (read-only history). */
    public function archive(DutyRoster $roster, User $actor): DutyRoster
    {
        return DB::transaction(function () use ($roster, $actor) {
            $roster = DutyRoster::whereKey($roster->id)->lockForUpdate()->firstOrFail();
            if (! $roster->isPublished()) {
                throw ValidationException::withMessages(['roster' => 'Only a published roster can be archived.']);
            }
            $roster->forceFill(['status' => 'archived'])->save();

            AuditLogger::record('update', $roster, old: ['status' => 'published'], new: ['status' => 'archived'],
                module: 'hr', pageKey: 'B13.3', reason: 'Roster archived', user: $actor);

            return $roster->fresh();
        });
    }

    /** Draft rosters may be discarded (soft delete, D-7). */
    public function discard(DutyRoster $roster, string $reason, User $actor): void
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A reason is required to discard a roster.']);
        }

        DB::transaction(function () use ($roster, $reason, $actor) {
            $roster = DutyRoster::whereKey($roster->id)->lockForUpdate()->firstOrFail();
            if (! $roster->isDraft()) {
                throw ValidationException::withMessages(['roster' => 'Only a draft roster can be discarded.']);
            }
            $roster->delete();

            AuditLogger::record('delete', $roster, old: ['status' => 'draft', 'period' => $roster->period_month],
                module: 'hr', pageKey: 'B13.3', reason: "Roster discarded: {$reason}", user: $actor);
        });
    }

    /**
     * The scheduling grid: staff rows × month days, cells, approved/pending
     * leave overlay, holidays and per-day coverage by shift.
     */
    public function matrix(DutyRoster $roster): array
    {
        [$start, $end] = $this->monthBounds($roster->period_month);
        $period = collect(Carbon::parse($start)->daysUntil(Carbon::parse($end)->addDay()))
            ->filter(fn (Carbon $d) => $d->toDateString() <= $end)->values();

        $shifts = $roster->shifts()->with('shiftDefinition:id,code,name,colour,start_time,end_time')->get();

        // Rows: active department staff at this facility + anyone already rostered.
        $staff = Staff::query()
            ->where(fn ($q) => $q
                ->where(fn ($d) => $d->where('department_id', $roster->department_id)->where('active', true)
                    ->whereNotIn('employment_status', self::BLOCKED_STAFF_STATUSES))
                ->orWhereIn('id', $shifts->pluck('staff_id')))
            ->forBranch($roster->branch_id)
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'designation_id', 'employment_status'])
            ->load('designation:id,name');

        $cells = [];
        foreach ($shifts as $s) {
            $cells[$s->staff_id][$s->shift_date->toDateString()] = [
                'id' => $s->id,
                'shift_definition_id' => $s->shift_definition_id,
                'code' => $s->shiftDefinition?->code,
                'name' => $s->shiftDefinition?->name,
                'colour' => $s->shiftDefinition?->colour,
            ];
        }

        $leave = [];
        LeaveRequest::query()->withoutGlobalScope(BranchScope::class)
            ->whereIn('staff_id', $staff->pluck('id'))
            ->counting()->overlapping($start, $end)
            ->with('leaveType:id,name')
            ->get()
            ->each(function (LeaveRequest $l) use (&$leave, $start, $end) {
                $from = max($l->starts_at->toDateString(), $start);
                $to = min($l->ends_at->toDateString(), $end);
                foreach (Carbon::parse($from)->daysUntil(Carbon::parse($to)->addDay()) as $d) {
                    if ($d->toDateString() > $to) {
                        break;
                    }
                    $leave[$l->staff_id][$d->toDateString()] = ['status' => $l->status, 'type' => $l->leaveType?->name];
                }
            });

        $holidays = Holiday::query()->forBranch($roster->branch_id)->where('active', true)->get(['name', 'date', 'recurs_yearly'])
            ->mapWithKeys(function (Holiday $h) use ($roster) {
                $date = Carbon::parse($h->date);
                if ($h->recurs_yearly) {
                    $date = $date->setYear((int) substr($roster->period_month, 0, 4));
                }

                return [$date->toDateString() => $h->name];
            })->filter(fn ($n, $d) => $d >= $start && $d <= $end)->all();

        $coverage = $shifts->groupBy(fn ($s) => $s->shift_date->toDateString())
            ->map(fn (Collection $day) => $day->countBy(fn ($s) => $s->shiftDefinition?->code ?? '?'))
            ->all();

        return [
            'days' => $period->map(fn (Carbon $d) => [
                'date' => $d->toDateString(),
                'day' => $d->day,
                'weekday' => $d->format('D'),
                'weekend' => $d->isWeekend(),
                'holiday' => $holidays[$d->toDateString()] ?? null,
            ])->all(),
            'staff' => $staff->map(fn (Staff $s) => [
                'id' => $s->id, 'code' => $s->code, 'name' => $s->name,
                'designation' => $s->designation?->name,
                'shift_count' => count($cells[$s->id] ?? []),
            ])->values()->all(),
            'cells' => $cells,
            'leave' => $leave,
            'coverage' => $coverage,
            'shift_count' => $shifts->count(),
        ];
    }

    /** Title of another live roster holding this staff member on $date. */
    protected function liveShiftElsewhere(int $staffId, string $date, int $exceptRosterId): ?string
    {
        $row = DutyRosterShift::withoutGlobalScopes()
            ->join('duty_rosters', 'duty_rosters.id', '=', 'duty_roster_shifts.duty_roster_id')
            ->where('duty_roster_shifts.staff_id', $staffId)
            ->whereDate('duty_roster_shifts.shift_date', $date)
            ->where('duty_rosters.id', '!=', $exceptRosterId)
            ->where('duty_rosters.company_id', \App\Support\TenantContext::companyId())
            ->whereIn('duty_rosters.status', self::LIVE)
            ->whereNull('duty_rosters.deleted_at')
            ->value('duty_rosters.title');

        return $row ?: null;
    }

    /** The pending/approved leave covering $date for this staff member. */
    protected function leaveOn(int $staffId, string $date): ?LeaveRequest
    {
        return LeaveRequest::query()->withoutGlobalScope(BranchScope::class)
            ->where('staff_id', $staffId)->counting()->overlapping($date, $date)
            ->orderByRaw("CASE WHEN status = 'approved' THEN 0 ELSE 1 END")
            ->first();
    }

    protected function assertMonth(string $month): void
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            throw ValidationException::withMessages(['period_month' => 'Use the YYYY-MM month format.']);
        }
    }

    /** @return array{0:string,1:string} */
    protected function monthBounds(string $month): array
    {
        $first = Carbon::parse($month.'-01');

        return [$first->toDateString(), $first->copy()->endOfMonth()->toDateString()];
    }
}
