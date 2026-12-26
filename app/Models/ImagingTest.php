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

/** A7.2 — the imaging procedure catalogue: what B5.8 orders against.
 *  Modality carries the ionizing flag (pregnancy check); `uses_contrast`
 *  marks iodinated studies (allergy check); `price` seeds the F-3
 *  order-originated charge. */
class ImagingTest extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'active' => 'boolean',
        'uses_contrast' => 'boolean',
        'display_order' => 'integer',
        'duration_minutes' => 'integer',
        'price' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::creating(fn (ImagingTest $m) => $m->created_by ??= Auth::id());
        static::updating(fn (ImagingTest $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'imaging_test_branch')->withTimestamps();
    }

    public function modality(): BelongsTo
    {
        return $this->belongsTo(ImagingModality::class, 'imaging_modality_id');
    }

    public function bodyRegion(): BelongsTo
    {
        return $this->belongsTo(BodyRegion::class);
    }

    /** A7.5 — the agent this study defaults to (the checklist
     *  prefills it; `uses_contrast` stays the coarse flag). */
    public function contrastAgent(): BelongsTo
    {
        return $this->belongsTo(ContrastAgent::class);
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

    public function orderItems(): HasMany
    {
        return $this->hasMany(ImagingOrderItem::class);
    }

    public function usageCount(): int
    {
        return $this->orderItems()->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }
}
