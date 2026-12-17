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

/** A5.7 — allergen catalogue: the substances a patient can react
 *  to. `category` splits drug allergies from everything else — the
 *  C-2 prescription check (B5.6) only fires on category='drug'. */
class Allergen extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    public const CATEGORIES = ['drug', 'food', 'environment', 'contact', 'other'];

    protected $casts = [
        'active' => 'boolean',
        'display_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (Allergen $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Allergen $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'allergen_branch')->withTimestamps();
    }

    /** Standard master forBranch contract (S-7): unrestricted rows
     *  + rows granted to the facility. */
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
        return $this->hasMany(PatientAllergy::class);
    }

    /** Delete guard — an allergen on any patient's list stays (D-7). */
    public function usageCount(): int
    {
        return $this->patientAllergies()->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }
}
