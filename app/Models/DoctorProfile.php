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

/** A3.4 — Doctor profile: the clinical layer on a staff record — one
 *  profile per staff member, gated by designation.is_clinical.
 *  Appointments (B2.x) and schedules (A3.5) book against this row. */
#[Fillable([
    'code', 'name', 'description', 'staff_id', 'specialty_id',
    'sub_specialty_id', 'council_id', 'registration_number',
    'consultation_fee', 'clinic_id', 'room_id', 'can_order',
    'can_prescribe', 'has_admitting_rights', 'display_order', 'active',
])]
class DoctorProfile extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $table = 'doctor_profiles';

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    public function specialty(): BelongsTo
    {
        return $this->belongsTo(Specialty::class);
    }

    public function subSpecialty(): BelongsTo
    {
        return $this->belongsTo(Specialty::class, 'sub_specialty_id');
    }

    public function council(): BelongsTo
    {
        return $this->belongsTo(ProfessionalCouncil::class, 'council_id');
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
        return $this->belongsToMany(Branch::class, 'doctor_profile_branch')->withTimestamps();
    }

    protected static function booted(): void
    {
        static::creating(fn (DoctorProfile $m) => $m->created_by ??= Auth::id());
        static::updating(fn (DoctorProfile $m) => $m->updated_by = Auth::id());
    }

    protected function casts(): array
    {
        return [
            'consultation_fee' => 'decimal:2',
            'can_order' => 'boolean',
            'can_prescribe' => 'boolean',
            'has_admitting_rights' => 'boolean',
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

    /** Specialty label including the sub-specialty: "Medicine › Cardiology". */
    public function specialtyLabel(): ?string
    {
        $base = $this->specialty?->name;

        return $this->subSpecialty
            ? "{$base} › {$this->subSpecialty->name}"
            : $base;
    }

    /** In-use = schedules (A3.5), appointment bookings (B2.x) or
     *  visits (B3.x) pointing here (D-7). Counted outside the tenant
     *  scopes so a hidden reference can't dangle. */
    public function usageCount(): int
    {
        return DoctorSchedule::withoutGlobalScopes()
                ->where('doctor_profile_id', $this->id)->count()
            + Appointment::withoutGlobalScopes()
                ->where('doctor_profile_id', $this->id)->count()
            + Visit::withoutGlobalScopes()
                ->where('doctor_profile_id', $this->id)->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }
}
