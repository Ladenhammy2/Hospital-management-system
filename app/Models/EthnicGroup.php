<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A4.9 — Ethnic group / tribe master row; parent_id nests a clan
 *  under its tribe, region_id links the area of origin. */
class EthnicGroup extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'active' => 'boolean',
        'display_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (EthnicGroup $m) => $m->created_by ??= Auth::id());
        static::updating(fn (EthnicGroup $m) => $m->updated_by = Auth::id());
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(EthnicGroup::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(EthnicGroup::class, 'parent_id');
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'region_id');
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'ethnic_group_branch')->withTimestamps();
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

    /** Groups with sub-groups (clans) or patient links cannot be deleted. */
    public function usageCount(): int
    {
        return $this->children()->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }
}
