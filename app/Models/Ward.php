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

/** A2.3 — Ward / unit: inpatient unit holding beds. Optional owning
 *  department + default bed category (the ward's tariff class). */
#[Fillable([
    'code', 'name', 'description', 'department_id', 'bed_category_id',
    'location', 'phone_extension', 'display_order', 'active',
])]
class Ward extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function bedCategory(): BelongsTo
    {
        return $this->belongsTo(BedCategory::class);
    }

    public function beds(): HasMany
    {
        return $this->hasMany(Bed::class);
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'ward_branch')->withTimestamps();
    }

    protected static function booted(): void
    {
        static::creating(fn (Ward $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Ward $m) => $m->updated_by = Auth::id());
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

    /** In-use = beds attached (admissions hook in later). */
    public function usageCount(): int
    {
        return $this->beds()->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }
}
