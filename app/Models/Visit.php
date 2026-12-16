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

/** B3.x — the clinical encounter opened by a check-in: the object
 *  triage, consultation, orders and billing all hang off. It links
 *  back to the booking when the patient arrived by appointment; a
 *  pure walk-in has appointment_id null.
 *
 *  Statuses are queue-stage states, legal moves live in TRANSITIONS
 *  and are enforced by VisitService (D-9). open_key is the
 *  one-open-visit-per-patient guard — patient_id while the visit is
 *  live, nulled on completion/cancellation (V-8 via unique index).
 *  Cancelled/completed rows are kept (D-7). */
#[Fillable([
    'visit_number', 'patient_id', 'appointment_id', 'doctor_profile_id',
    'visit_type', 'status', 'check_in_notes', 'triage_notes', 'open_key',
    'arrived_at', 'completed_at', 'cancelled_at', 'cancelled_by',
    'cancellation_reason',
])]
class Visit extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = [
        'waiting_triage', 'in_triage', 'waiting_doctor',
        'in_consultation', 'completed', 'cancelled',
    ];

    public const TYPES = ['appointment', 'walk_in', 'emergency'];

    /** D-9 — legal forward transitions. Triage can be skipped
     *  (waiting_triage → waiting_doctor); cancellation is allowed
     *  until the consultation actually starts. */
    public const TRANSITIONS = [
        'waiting_triage' => ['in_triage', 'waiting_doctor', 'cancelled'],
        'in_triage' => ['waiting_doctor', 'cancelled'],
        'waiting_doctor' => ['in_consultation', 'cancelled'],
        'in_consultation' => ['completed'],
        'completed' => [],
        'cancelled' => [],
    ];

    public const OPEN = ['waiting_triage', 'in_triage', 'waiting_doctor', 'in_consultation'];

    protected function casts(): array
    {
        return [
            'arrived_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (Visit $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Visit $m) => $m->updated_by = Auth::id());
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    public function doctorProfile(): BelongsTo
    {
        return $this->belongsTo(DoctorProfile::class);
    }

    public function queueTokens(): HasMany
    {
        return $this->hasMany(QueueToken::class);
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    public function canTransitionTo(string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$this->status] ?? [], true);
    }

    /** Latest token at a service point (one visit may hold several
     *  over its life — triage, then consultation, then lab…). */
    public function currentToken(?string $servicePoint = null): ?QueueToken
    {
        return $this->queueTokens()
            ->when($servicePoint, fn ($q) => $q->where('service_point', $servicePoint))
            ->latest('id')->first();
    }
}
