<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B5.12 — the clinician's review recommendation on the encounter
 *  (D-2). `planned` until a real slot is booked through the B2.x
 *  engine (`appointment_id` → `booked`); a booked recommendation
 *  reads `done` once its appointment completes. Cancel is the only
 *  other move (D-9). `created_by` is the recommending clinician (C-9). */
#[Fillable([
    'fol_number', 'review_date', 'interval_days', 'reason',
    'instructions', 'doctor_profile_id', 'status', 'appointment_id',
    'patient_id', 'visit_id', 'encounter_id',
    'cancelled_by', 'cancellation_reason',
])]
class FollowUp extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['planned', 'booked', 'cancelled'];
    public const TRANSITIONS = [
        'planned' => ['booked', 'cancelled'],
        'booked' => ['cancelled'],
        'cancelled' => [],
    ];

    protected function casts(): array
    {
        return [
            'review_date' => 'date',
            'interval_days' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (FollowUp $m) => $m->created_by ??= Auth::id());
        static::updating(fn (FollowUp $m) => $m->updated_by = Auth::id());
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
    }

    public function encounter(): BelongsTo
    {
        return $this->belongsTo(Encounter::class);
    }

    public function doctorProfile(): BelongsTo
    {
        return $this->belongsTo(DoctorProfile::class);
    }

    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    public function recommendedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function canTransitionTo(string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$this->status] ?? [], true);
    }

    /** The display status — `done` derives from the linked booking
     *  completing; the stored row only knows planned/booked/cancelled. */
    public function displayStatus(): string
    {
        if ($this->status === 'booked' && $this->appointment?->status === 'completed') {
            return 'done';
        }

        return $this->status;
    }
}
