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

/** A2.6 — Bed category / ward type: the tariff band beds and wards
 *  bill at (D-3 inpatient reserve — rates feed bed-day billing later). */
#[Fillable(['code', 'name', 'description', 'daily_rate', 'display_order', 'active'])]
class BedCategory extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'bed_category_branch')->withTimestamps();
    }

    protected static function booted(): void
    {
        static::creating(fn (BedCategory $m) => $m->created_by ??= Auth::id());
        static::updating(fn (BedCategory $m) => $m->updated_by = Auth::id());
    }

    protected function casts(): array
    {
        return ['daily_rate' => 'decimal:2', 'active' => 'boolean'];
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

    /** In-use = wards defaulting to it or beds overriding with it. */
    public function usageCount(): int
    {
        return Ward::withoutGlobalScopes()->where('bed_category_id', $this->id)->count()
            + Bed::withoutGlobalScopes()->where('bed_category_id', $this->id)->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }
}
