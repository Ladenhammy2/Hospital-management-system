<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A5.8 — reaction severity vocabulary (mild / moderate / severe /
 *  life-threatening, seeded by ClinicalCatalogueSeeder). A real
 *  master so a facility can extend the scale; the seeded codes are
 *  the conventional set. */
class ReactionSeverity extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'active' => 'boolean',
        'display_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (ReactionSeverity $m) => $m->created_by ??= Auth::id());
        static::updating(fn (ReactionSeverity $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'reaction_severity_branch')->withTimestamps();
    }

    public function scopeForBranch(Builder $query, ?int $branchId): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereDoesntHave('facilities')
            ->when($branchId, fn (Builder $s) => $s->orWhereHas(
                'facilities', fn (Builder $f) => $f->where('branches.id', $branchId)
            ))
        );
    }

    public function patientAllergies(): HasMany
    {
        return $this->hasMany(PatientAllergy::class, 'severity_id');
    }

    public function usageCount(): int
    {
        return $this->patientAllergies()->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }
}
