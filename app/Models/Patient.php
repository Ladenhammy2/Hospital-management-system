<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B1.1 — permanent patient record. MRN and registered_at are
 *  system-generated and never edited; branch_id (the registering
 *  facility) comes from the actor's tenant context only. */
class Patient extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['active', 'dormant', 'deceased'];

    // Identity/scope/sequence fields are server-written only (Z-7).
    protected $guarded = [
        'id', 'company_id', 'branch_id', 'mrn', 'registered_at',
        'status', 'merged_into_id', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'registered_at' => 'datetime',
        'dob' => 'date',
        'dob_estimated' => 'boolean',
        'is_unidentified' => 'boolean',
        'estimated_age_years' => 'integer',
        'estimated_age_months' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (Patient $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Patient $m) => $m->updated_by = Auth::id());
    }

    public function title(): BelongsTo { return $this->belongsTo(Title::class); }
    public function gender(): BelongsTo { return $this->belongsTo(Gender::class); }
    public function idType(): BelongsTo { return $this->belongsTo(IdType::class); }
    public function nationality(): BelongsTo { return $this->belongsTo(Nationality::class); }
    public function ethnicGroup(): BelongsTo { return $this->belongsTo(EthnicGroup::class); }
    public function religion(): BelongsTo { return $this->belongsTo(Religion::class); }
    public function maritalStatus(): BelongsTo { return $this->belongsTo(MaritalStatus::class); }
    public function occupation(): BelongsTo { return $this->belongsTo(Occupation::class); }
    public function educationLevel(): BelongsTo { return $this->belongsTo(EducationLevel::class); }
    public function language(): BelongsTo { return $this->belongsTo(Language::class); }
    public function location(): BelongsTo { return $this->belongsTo(Location::class); }
    public function bloodGroup(): BelongsTo { return $this->belongsTo(BloodGroup::class); }
    public function category(): BelongsTo { return $this->belongsTo(PatientCategory::class, 'patient_category_id'); }
    public function referralSource(): BelongsTo { return $this->belongsTo(ReferralSource::class); }
    public function nokRelationship(): BelongsTo { return $this->belongsTo(RelationshipType::class, 'nok_relationship_id'); }
    public function mergedInto(): BelongsTo { return $this->belongsTo(Patient::class, 'merged_into_id'); }

    public function mergedFrom()
    {
        return $this->hasMany(Patient::class, 'merged_into_id');
    }

    public function documents()
    {
        return $this->hasMany(PatientDocument::class);
    }

    public function contacts()
    {
        return $this->hasMany(PatientContact::class);
    }

    public function categoryChanges()
    {
        return $this->hasMany(PatientCategoryChange::class);
    }

    public function sponsors()
    {
        return $this->hasMany(PatientSponsor::class);
    }

    public function appointments()
    {
        return $this->hasMany(Appointment::class);
    }

    public function visits()
    {
        return $this->hasMany(Visit::class);
    }

    public function referrals()
    {
        return $this->hasMany(Referral::class);
    }

    /** B5.5 — the permanent safety lists. */
    public function allergies()
    {
        return $this->hasMany(PatientAllergy::class);
    }

    public function activeAllergies()
    {
        return $this->allergies()->active();
    }

    /** Just the drug category — B5.6's C-2 check reads this. */
    public function activeDrugAllergies()
    {
        return $this->activeAllergies()
            ->where(fn ($q) => $q
                ->whereHas('allergen', fn ($a) => $a->where('category', 'drug'))
                ->orWhereNotNull('other_allergen'));
    }

    public function conditions()
    {
        return $this->hasMany(PatientCondition::class);
    }

    /** B5.15 — the immunisation card rows. */
    public function vaccinations()
    {
        return $this->hasMany(Vaccination::class);
    }

    public function currentConditions()
    {
        return $this->conditions()->current();
    }

    /** Structural references that block soft delete — merge targets,
     *  attached documents, contacts, sponsor links, appointments and
     *  visits; invoices/encounters plug in as they land (D-7). */
    public function usageCount(): int
    {
        return $this->mergedFrom()->count()
            + $this->documents()->count()
            + $this->contacts()->count()
            + $this->sponsors()->count()
            + Appointment::withoutGlobalScopes()->where('patient_id', $this->id)->count()
            + Visit::withoutGlobalScopes()->where('patient_id', $this->id)->count()
            + Referral::withoutGlobalScopes()->where('patient_id', $this->id)->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }

    public function fullName(): string
    {
        return trim(implode(' ', array_filter([
            $this->first_name, $this->middle_name, $this->last_name,
        ])));
    }

    /** Whole years of age for aggregation: real dob first, then the
     *  D-6 estimates (years alone, or months → under one year). NULL
     *  when nothing is recorded — reports bucket it as "Not recorded". */
    public function ageYears(): ?int
    {
        if ($this->dob) {
            return (int) $this->dob->age;
        }
        if ($this->estimated_age_years !== null) {
            return (int) $this->estimated_age_years;
        }
        if ($this->estimated_age_months !== null) {
            return 0;
        }

        return null;
    }

    /** "34 y", "7 m" for infants, or the stored estimate when dob is
     *  derived (D-6). */
    public function ageLabel(): ?string
    {
        if (! $this->dob) {
            return null;
        }

        $years = (int) $this->dob->age;
        if ($years >= 1) {
            return $years.' y'.($this->dob_estimated ? ' (est.)' : '');
        }

        $months = (int) $this->dob->diffInMonths(now());

        return $months.' m'.($this->dob_estimated ? ' (est.)' : '');
    }
}
