<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A9.5 — consultation fee schedule row: a doctor's fee for a
 *  (clinic, visit_type, patient_category) context. NULL dims are
 *  wildcards; the most specific active row wins at booking. */
class ConsultationFeeSchedule extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'fee' => 'decimal:2',
        'active' => 'boolean',
        'display_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (ConsultationFeeSchedule $m) => $m->created_by ??= Auth::id());
        static::updating(fn (ConsultationFeeSchedule $m) => $m->updated_by = Auth::id());
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(DoctorProfile::class, 'doctor_profile_id');
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function patientCategory(): BelongsTo
    {
        return $this->belongsTo(PatientCategory::class);
    }

    /** Resolve the fee for a booking context. NULL schedule dims are
     *  wildcards; the winner is the most specific active row (ties by
     *  display_order then id). Returns null when nothing matches —
     *  the caller falls back to doctor_profiles.consultation_fee. */
    public static function resolve(DoctorProfile $doctor, ?int $clinicId, ?string $visitType, ?int $patientCategoryId): ?float
    {
        $row = static::query()
            ->where('doctor_profile_id', $doctor->id)
            ->where('active', true)
            ->where(fn ($q) => $q->whereNull('clinic_id')->orWhere('clinic_id', $clinicId))
            ->where(fn ($q) => $q->whereNull('visit_type')->orWhere('visit_type', $visitType))
            ->where(fn ($q) => $q->whereNull('patient_category_id')->orWhere('patient_category_id', $patientCategoryId))
            ->get()
            ->sortBy([
                fn ($a, $b) => static::specificity($b) <=> static::specificity($a),
                'display_order',
                'id',
            ])
            ->first();

        return $row ? (float) $row->fee : null;
    }

    protected static function specificity(ConsultationFeeSchedule $row): int
    {
        return ($row->clinic_id !== null ? 1 : 0)
            + ($row->visit_type !== null ? 1 : 0)
            + ($row->patient_category_id !== null ? 1 : 0);
    }
}
