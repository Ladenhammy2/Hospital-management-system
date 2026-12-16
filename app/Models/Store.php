<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A2.8 — Store / stock location: main store, sub-stores and pharmacy
 *  stores that inventory (A8.x) hangs off. Sub-stores link to a parent. */
#[Fillable([
    'code', 'name', 'description', 'store_type', 'parent_id',
    'department_id', 'location', 'phone_extension', 'display_order', 'active',
])]
class Store extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public const TYPES = ['main', 'sub', 'pharmacy', 'ward'];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Store::class, 'parent_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'store_branch')->withTimestamps();
    }

    protected static function booted(): void
    {
        static::creating(fn (Store $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Store $m) => $m->updated_by = Auth::id());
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

    /** In-use = sub-stores attached (stock balances hook in with A8.x). */
    public function usageCount(): int
    {
        return $this->children()->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }

    public function typeLabel(): string
    {
        return ucfirst((string) $this->store_type);
    }
}
