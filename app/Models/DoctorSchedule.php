<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A3.5 — Doctor schedule: a recurring weekly availability block.
 *  Times resolve from the linked shift definition (A3.6) or the
 *  explicit start/end pair; end <= start crosses midnight. B2.x
 *  appointment availability computes from these rows. */
#[Fillable([
    'code', 'name', 'description', 'doctor_profile_id', 'day_of_week',
    'shift_definition_id', 'start_time', 'end_time', 'slot_length_minutes',
    'clinic_id', 'room_id', 'valid_from', 'valid_to', 'skip_holidays',
    'display_order', 'active',
])]
class DoctorSchedule extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    /** day_of_week = Carbon convention: 0 Sunday … 6 Saturday. */
    public const DAYS = [
        0 => 'Sunday', 1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday',
        4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday',
    ];

    public function doctorProfile(): BelongsTo
    {
        return $this->belongsTo(DoctorProfile::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(ShiftDefinition::class, 'shift_definition_id');
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'doctor_schedule_branch')->withTimestamps();
    }

    protected static function booted(): void
    {
        static::creating(fn (DoctorSchedule $m) => $m->created_by ??= Auth::id());
        static::updating(fn (DoctorSchedule $m) => $m->updated_by = Auth::id());
        static::saving(function (DoctorSchedule $m) {
            // A linked shift owns the times — keep the DB unambiguous.
            if ($m->shift_definition_id) {
                $m->start_time = null;
                $m->end_time = null;
            }
            // The name is a display label — derive it when left blank.
            if (blank($m->name)) {
                $m->name = $m->deriveLabel();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'day_of_week' => 'integer',
            'slot_length_minutes' => 'integer',
            'valid_from' => 'date',
            'valid_to' => 'date',
            'skip_holidays' => 'boolean',
            'active' => 'boolean',
        ];
    }

    /** Dropdown feeds: unrestricted rows + rows granted to the facility. */
    public function scopeForBranch(Builder $query, ?int $branchId): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereDoesntHave('facilities')
            ->when($branchId, fn (Builder $s) => $s->orWhereHas(
                'facilities', fn (Builder $f) => $f->where('branches.id', $branchId)
            ))
        );
    }

    private static function toMinutes(?string $time): ?int
    {
        if ($time === null || $time === '') {
            return null;
        }

        return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
    }

    /** Effective window start in minutes — shift-supplied or explicit. */
    public function startMinutes(): ?int
    {
        if ($this->shift_definition_id) {
            return self::toMinutes($this->shift?->start_time);
        }

        return self::toMinutes($this->start_time);
    }

    /** Effective window end — wrapped past midnight when end <= start. */
    public function endMinutes(): ?int
    {
        $start = $this->startMinutes();
        $end = $this->shift_definition_id
            ? self::toMinutes($this->shift?->end_time)
            : self::toMinutes($this->end_time);

        if ($start === null || $end === null) {
            return null;
        }

        return $end <= $start ? $end + 1440 : $end;
    }

    /** The window crosses midnight when end <= start. */
    public function isOvernight(): bool
    {
        $end = $this->shift_definition_id ? $this->shift?->end_time : $this->end_time;
        $start = $this->shift_definition_id ? $this->shift?->start_time : $this->start_time;

        return $start !== null && $end !== null && (string) $end <= (string) $start;
    }

    /** "Mon 08:00–14:00" (+ "(+1)" when overnight); uses the shift name
     *  for its window when linked. */
    public function windowLabel(): string
    {
        if ($this->shift) {
            return $this->shift->name.' '.$this->shift->timeRange();
        }

        $fmt = config('clinic.time_format', 'H:i');
        $start = $this->start_time ? substr((string) $this->start_time, 0, 5) : '—';
        $end = $this->end_time ? substr((string) $this->end_time, 0, 5) : '—';
        $range = "{$start} – {$end}";

        return $this->isOvernight() ? $range.' (+1)' : $range;
    }

    public function dayLabel(): string
    {
        return self::DAYS[$this->day_of_week] ?? '?';
    }

    /** Booking slots per session, floor division on the window. */
    public function slotsCount(): ?int
    {
        $start = $this->startMinutes();
        $end = $this->endMinutes();
        if ($start === null || $end === null || ! $this->slot_length_minutes) {
            return null;
        }

        return intdiv($end - $start, $this->slot_length_minutes);
    }

    /** "01/01/2027 – 31/03/2027" honoring the date default; "Ongoing". */
    public function effectiveLabel(): string
    {
        if (! $this->valid_from && ! $this->valid_to) {
            return 'Ongoing';
        }
        $fmt = config('clinic.date_format', 'd/m/Y');

        return ($this->valid_from?->format($fmt) ?? '…').' – '.($this->valid_to?->format($fmt) ?? '…');
    }

    /** Auto label when name is left blank: "Dr. X · Mon 08:00–14:00 @ Clinic". */
    public function deriveLabel(): string
    {
        $doctor = $this->doctorProfile?->name ?? DoctorProfile::find($this->doctor_profile_id)?->name ?? 'Doctor';
        $clinic = $this->clinic?->name ?? Clinic::find($this->clinic_id)?->name ?? '';

        return trim("{$doctor} · ".substr($this->dayLabel(), 0, 3).' '.$this->windowLabel()
            .($clinic ? " @ {$clinic}" : ''));
    }

    /** In-use = appointment bookings referencing this block (D-7). */
    public function usageCount(): int
    {
        return Appointment::withoutGlobalScopes()
            ->where('doctor_schedule_id', $this->id)->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }
}
