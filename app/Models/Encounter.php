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

/** D-2 — the encounter a visit's clinical work happens inside.
 *  Open while the consultation runs (ended_at null); closed on
 *  sign-off (B5.2). Everything doctor-side hangs off this row. */
#[Fillable(['visit_id', 'encounter_type', 'doctor_profile_id', 'started_by', 'started_at', 'ended_at'])]
class Encounter extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const TYPES = ['outpatient', 'inpatient', 'emergency'];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (Encounter $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Encounter $m) => $m->updated_by = Auth::id());
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
    }

    public function doctorProfile(): BelongsTo
    {
        return $this->belongsTo(DoctorProfile::class);
    }

    public function startedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    public function consultationNotes(): HasMany
    {
        return $this->hasMany(ConsultationNote::class);
    }

    public function prescriptions(): HasMany
    {
        return $this->hasMany(Prescription::class);
    }

    public function labOrders(): HasMany
    {
        return $this->hasMany(LabOrder::class);
    }

    public function imagingOrders(): HasMany
    {
        return $this->hasMany(ImagingOrder::class);
    }

    public function procedureOrders(): HasMany
    {
        return $this->hasMany(ProcedureOrder::class);
    }

    /** B5.10 — referral letters issued during this encounter (out
     *  direction only; inbound referrals are B3.6's tracker). */
    public function referralLetters(): HasMany
    {
        return $this->hasMany(Referral::class)->where('direction', 'out');
    }

    /** B5.11 — medical certificates / sick notes issued here. */
    public function medicalCertificates(): HasMany
    {
        return $this->hasMany(MedicalCertificate::class);
    }

    /** B5.12 — review / follow-up plans recommended here. */
    public function followUps(): HasMany
    {
        return $this->hasMany(FollowUp::class);
    }

    public function diagnoses(): HasMany
    {
        return $this->hasMany(Diagnosis::class);
    }

    public function isOpen(): bool
    {
        return $this->ended_at === null;
    }
}
