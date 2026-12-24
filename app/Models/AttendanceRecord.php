<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B13.1 — One staff member's attendance for one day. Links the
 *  rostered shift it is measured against (late / overtime minutes)
 *  and the approved leave that excuses it. Supervisor verification
 *  locks the record for payroll (B13.4 reads verified rows only). */
class AttendanceRecord extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['present', 'absent', 'late', 'half_day', 'on_leave', 'rest_day'];

    public const VERIFICATION = ['pending', 'verified'];

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected function casts(): array
    {
        return [
            'attendance_date' => 'date:Y-m-d',
            'clock_in_at' => 'datetime',
            'clock_out_at' => 'datetime',
            'late_minutes' => 'integer',
            'overtime_minutes' => 'integer',
            'worked_minutes' => 'integer',
            'verified_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (AttendanceRecord $m) => $m->created_by ??= Auth::id());
        static::updating(fn (AttendanceRecord $m) => $m->updated_by = Auth::id());
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    public function shiftDefinition(): BelongsTo
    {
        return $this->belongsTo(ShiftDefinition::class);
    }

    public function rosterShift(): BelongsTo
    {
        return $this->belongsTo(DutyRosterShift::class, 'duty_roster_shift_id');
    }

    public function leaveRequest(): BelongsTo
    {
        return $this->belongsTo(LeaveRequest::class);
    }

    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function isVerified(): bool
    {
        return $this->verification_status === 'verified';
    }

    /** Paid-day statuses (worked or excused); absent is unpaid. */
    public function isPaidDay(): bool
    {
        return $this->status !== 'absent';
    }
}
