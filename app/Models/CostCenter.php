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
use Illuminate\Support\Facades\DB;

/** A2.7 — Cost center: GL rollup for departmental postings (F-rules
 *  feed). Optional parent for hierarchy; departments reference it. */
#[Fillable([
    'code', 'name', 'description', 'parent_id', 'gl_code',
    'display_order', 'active',
])]
class CostCenter extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public function parent(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(CostCenter::class, 'parent_id');
    }

    public function departments(): HasMany
    {
        return $this->hasMany(Department::class, 'cost_center_id');
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'cost_center_branch')->withTimestamps();
    }

    protected static function booted(): void
    {
        static::creating(fn (CostCenter $m) => $m->created_by ??= Auth::id());
        static::updating(fn (CostCenter $m) => $m->updated_by = Auth::id());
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

    /** In-use = departments posting to it or child cost centers.
     *  Raw lookup on departments — the reference must count even when
     *  the department row sits outside the actor's scope. */
    public function usageCount(): int
    {
        return Department::withoutGlobalScopes()->where('cost_center_id', $this->id)->count()
            + $this->children()->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }
}
