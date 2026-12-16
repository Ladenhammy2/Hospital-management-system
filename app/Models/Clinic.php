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

/** A2.2 — Clinic / sub-department: the bookable unit under a department
 *  (is_bookable=false → grouping sub-department only). */
#[Fillable([
    'code', 'name', 'description', 'department_id', 'is_bookable',
    'location', 'phone_extension', 'display_order', 'active',
])]
class Clinic extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function rooms(): HasMany
    {
        return $this->hasMany(Room::class);
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'clinic_branch')->withTimestamps();
    }

    protected static function booted(): void
    {
        static::creating(fn (Clinic $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Clinic $m) => $m->updated_by = Auth::id());
    }

    protected function casts(): array
    {
        return ['is_bookable' => 'boolean', 'active' => 'boolean'];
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

    /** In-use = rooms attached (appointments hook in later). */
    public function usageCount(): int
    {
        return $this->rooms()->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }
}
