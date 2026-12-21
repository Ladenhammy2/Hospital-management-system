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

/** A8.22 — master reason for non-clinical stock movements (I-5).
 *  `requires_approval` switches a movement to a two-person flow (Z-4):
 *  the posting stores `approved_by`, which must differ from `created_by`. */
class StockAdjustmentReason extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'active' => 'boolean',
        'requires_approval' => 'boolean',
        'display_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (StockAdjustmentReason $m) => $m->created_by ??= Auth::id());
        static::updating(fn (StockAdjustmentReason $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'stock_adjustment_reasons_branch')->withTimestamps();
    }

    public function movements(): HasMany
    {
        return $this->hasMany(PharmacyStockMovement::class, 'adjustment_reason_id');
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

    public function isInUse(): bool
    {
        return $this->movements()->exists();
    }
}
