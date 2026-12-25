<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A8.2 — item sub-categories: the second level under an item
 *  category (tablets under medicines, sutures under consumables). */
class ItemSubcategory extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    protected $casts = ['active' => 'boolean', 'display_order' => 'integer'];

    protected static function booted(): void
    {
        static::creating(fn (ItemSubcategory $m) => $m->created_by ??= Auth::id());
        static::updating(fn (ItemSubcategory $m) => $m->updated_by = Auth::id());
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ItemCategory::class, 'item_category_id');
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'item_subcategory_branch')->withTimestamps();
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

    /** In use = assigned to a drug. */
    public function isInUse(): bool
    {
        return Drug::where('item_subcategory_id', $this->id)->exists();
    }
}
