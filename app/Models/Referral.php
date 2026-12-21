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

/** B3.6 — a referral's tracking record. `direction` discriminates:
 *  out = we send the patient to another facility; in = another
 *  facility sent them to us. `referrer_id`/`facility_name` is "the
 *  other end" — destination for out, source for in.
 *
 *  Statuses change only through ReferralService::transition() (D-9):
 *  the TRANSITIONS map is the legal machine and the timestamp/audit
 *  bookkeeping lives there — rows written by hand are invalid. */
#[Fillable([
    'referral_number', 'direction', 'patient_id', 'visit_id', 'encounter_id',
    'referrer_id', 'facility_name', 'specialty_id', 'urgency',
    'reason', 'referral_reason_id', 'clinical_summary', 'diagnosis_snapshot',
    'status', 'sent_at', 'responded_at',
    'completed_at', 'response_note', 'cancelled_by', 'cancellation_reason',
])]
class Referral extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const DIRECTIONS = ['in', 'out'];
    public const URGENCIES = ['routine', 'urgent', 'emergency'];

    public const STATUSES = [
        'draft', 'sent', 'accepted', 'rejected', 'completed', 'cancelled',
    ];

    /** The legal state machine (D-9). draft→sent registers it with the
     *  other end; sent→accepted/rejected is their answer; accepted→
     *  completed closes the loop when the patient was actually seen. */
    public const TRANSITIONS = [
        'draft' => ['sent', 'cancelled'],
        'sent' => ['accepted', 'rejected', 'completed', 'cancelled'],
        'accepted' => ['completed', 'cancelled'],
        'rejected' => [],
        'completed' => [],
        'cancelled' => [],
    ];

    public const TERMINAL = ['rejected', 'completed', 'cancelled'];

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'responded_at' => 'datetime',
            'completed_at' => 'datetime',
            'diagnosis_snapshot' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (Referral $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Referral $m) => $m->updated_by = Auth::id());
    }

    public function canTransitionTo(string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$this->status] ?? [], true);
    }

    /** Still actionable — not yet answered or closed. */
    public function isOpen(): bool
    {
        return ! in_array($this->status, self::TERMINAL, true);
    }

    /** The external party's display name — master or free text. */
    public function facilityLabel(): string
    {
        return $this->referrer?->name ?? $this->facility_name ?? '—';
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

    public function referralReason(): BelongsTo
    {
        return $this->belongsTo(ReferralReason::class);
    }

    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(Referrer::class);
    }

    public function specialty(): BelongsTo
    {
        return $this->belongsTo(Specialty::class);
    }
}
