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

/** A8.1 — item categories: the top-level grouping for drugs
 *  (medicines, consumables, vaccines…). Sub-categories hang off it
 *  (A8.2); the drug form picks both. */
class ItemCategory extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    protected $casts = ['active' => 'boolean', 'display_order' => 'integer'];

    protected static function booted(): void
    {
        static::creating(fn (ItemCategory $m) => $m->created_by ??= Auth::id());
        static::updating(fn (ItemCategory $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'item_category_branch')->withTimestamps();
    }

    public function subcategories(): HasMany
    {
        return $this->hasMany(ItemSubcategory::class);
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

    /** In use = assigned to a drug or owning sub-categories. */
    public function isInUse(): bool
    {
        return Drug::where('item_category_id', $this->id)->exists()
            || $this->subcategories()->exists();
    }
}
