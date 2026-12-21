<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B2.x — a booked slot: patient × doctor × date × window.
 *  Statuses follow the shared appointment-status-badge vocabulary;
 *  legal transitions live in TRANSITIONS and are enforced by
 *  AppointmentService (D-9). slot_key carries the unique
 *  doctor|date|start claim — null once cancelled so the slot is
 *  released for rebooking. Cancelled/no-show rows are kept (D-7). */
#[Fillable([
    'appointment_number', 'patient_id', 'doctor_profile_id',
    'doctor_schedule_id', 'clinic_id', 'room_id', 'appointment_date',
    'start_time', 'end_time', 'slot_key', 'status', 'source',
    'visit_type', 'consultation_fee', 'reason', 'booked_by',
    'checked_in_at', 'completed_at', 'cancelled_at', 'cancelled_by',
    'cancellation_reason', 'no_show_at', 'reschedule_count',
])]
class Appointment extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = [
        'scheduled', 'checked_in', 'in_consultation',
        'completed', 'cancelled', 'no_show',
    ];

    public const SOURCES = ['reception', 'walk_in', 'phone', 'portal', 'consult'];

    /** D-9 — legal forward transitions. Rescheduling is not a status
     *  transition: it rewrites the slot and is allowed from
     *  scheduled/no_show only (handled by the service). */
    public const TRANSITIONS = [
        'scheduled' => ['checked_in', 'cancelled', 'no_show'],
        'checked_in' => ['in_consultation', 'cancelled'],
        'in_consultation' => ['completed'],
        'completed' => [],
        'cancelled' => [],
        'no_show' => [],
    ];

    /** Statuses from which a reschedule may revive/rewrite the row. */
    public const RESCHEDULABLE = ['scheduled', 'no_show'];

    protected function casts(): array
    {
        return [
            'appointment_date' => 'date',
            'consultation_fee' => 'decimal:2',
            'checked_in_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'no_show_at' => 'datetime',
            'reschedule_count' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (Appointment $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Appointment $m) => $m->updated_by = Auth::id());
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function doctorProfile(): BelongsTo
    {
        return $this->belongsTo(DoctorProfile::class);
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(DoctorSchedule::class, 'doctor_schedule_id');
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function bookedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'booked_by');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function reminders(): HasMany
    {
        return $this->hasMany(AppointmentReminder::class);
    }

    /** B3.x — the encounter this booking opened at check-in
     *  (visits.appointment_id is unique — one visit per booking). */
    public function visit()
    {
        return $this->hasOne(Visit::class);
    }

    /** A live booking still occupies its slot on the grid. */
    public function occupiesSlot(): bool
    {
        return $this->status !== 'cancelled';
    }

    public function startMinutes(): int
    {
        return (int) substr((string) $this->start_time, 0, 2) * 60
            + (int) substr((string) $this->start_time, 3, 2);
    }

    /** End in minutes — end <= start wraps past midnight (+1440),
     *  matching the DoctorSchedule overnight convention. */
    public function endMinutes(): int
    {
        $end = (int) substr((string) $this->end_time, 0, 2) * 60
            + (int) substr((string) $this->end_time, 3, 2);

        return $end <= $this->startMinutes() ? $end + 1440 : $end;
    }

    public function canTransitionTo(string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$this->status] ?? [], true);
    }
}
