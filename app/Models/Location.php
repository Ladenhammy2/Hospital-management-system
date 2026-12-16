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

/**
 * A4.11 — Location hierarchy row (Country → State → County → Payam →
 * Boma → Village). The management page lands later; the table already
 * backs A4.8 nationality.country and A4.9 ethnic-group.region links.
 */
class Location extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public const LEVELS = ['country', 'state', 'county', 'payam', 'boma', 'village'];

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'active' => 'boolean',
        'display_order' => 'integer',
        'latitude' => 'float',
        'longitude' => 'float',
    ];

    protected static function booted(): void
    {
        static::creating(fn (Location $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Location $m) => $m->updated_by = Auth::id());
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Location::class, 'parent_id');
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'location_branch')->withTimestamps();
    }

    public function scopeLevel(Builder $query, string $level): Builder
    {
        return $query->where('level', $level);
    }

    /** Ancestor chain root-first: [{id,name,level}] for crumbs/path. */
    public function ancestors(): array
    {
        $chain = [];
        $cur = $this->parent;

        while ($cur) {
            array_unshift($chain, ['id' => $cur->id, 'name' => $cur->name, 'level' => $cur->level]);
            $cur = $cur->parent;
        }

        return $chain;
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

    /** Children + master records + patients referencing this location
     *  block deletion — deactivate instead (spec A4.11). Patients are
     *  counted company-wide (the branch scope would hide other
     *  facilities' patients and leave dangling FKs). */
    public function usageCount(): int
    {
        return $this->children()->count()
            + Nationality::where('country_id', $this->id)->count()
            + EthnicGroup::where('region_id', $this->id)->count()
            + Referrer::where('location_id', $this->id)->count()
            + Patient::withoutGlobalScope(\App\Scopes\BranchScope::class)
                ->where('location_id', $this->id)->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }
}
