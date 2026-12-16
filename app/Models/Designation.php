<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A3.2 — Designation master. Job titles that classify staff;
 *  is_clinical flags designations whose holders may carry a doctor
 *  profile (A3.4) and appear as appointment providers. */
#[Fillable([
    'code', 'name', 'description', 'category', 'seniority', 'is_clinical',
    'display_order', 'active',
])]
class Designation extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public const CATEGORIES = ['medical', 'nursing', 'allied_health', 'administrative', 'support'];

    public const SENIORITIES = ['entry', 'junior', 'mid', 'senior', 'lead', 'consultant'];

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'designation_branch')->withTimestamps();
    }

    protected static function booted(): void
    {
        static::creating(fn (Designation $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Designation $m) => $m->updated_by = Auth::id());
    }

    protected function casts(): array
    {
        return [
            'is_clinical' => 'boolean',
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

    /** In-use = staff holding this title (raw cross-scope count —
     *  staff outside the actor's scope still block deletion). */
    public function usageCount(): int
    {
        return Staff::withoutGlobalScopes()->where('designation_id', $this->id)->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }

    public function categoryLabel(): string
    {
        return ucwords(str_replace('_', ' ', (string) $this->category));
    }
}
