<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A2.5 — Bed: a physical bed under a ward. Status is a display flag
 *  now (D-3); occupancy moves through admission workflows later. */
#[Fillable([
    'code', 'name', 'description', 'ward_id', 'bed_category_id',
    'status', 'display_order', 'active',
])]
class Bed extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['available', 'occupied', 'maintenance', 'reserved'];

    public function ward(): BelongsTo
    {
        return $this->belongsTo(Ward::class);
    }

    /** Effective tariff band: bed override, else the ward's default. */
    public function bedCategory(): BelongsTo
    {
        return $this->belongsTo(BedCategory::class);
    }

    public function effectiveCategory(): ?BedCategory
    {
        return $this->bedCategory ?? $this->ward?->bedCategory;
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'bed_branch')->withTimestamps();
    }

    protected static function booted(): void
    {
        static::creating(fn (Bed $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Bed $m) => $m->updated_by = Auth::id());
    }

    protected function casts(): array
    {
        return ['active' => 'boolean'];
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

    /** Admission assignments hook in here when IPD lands. */
    public function usageCount(): int
    {
        return 0;
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }

    public function statusLabel(): string
    {
        return ucfirst((string) $this->status);
    }
}
