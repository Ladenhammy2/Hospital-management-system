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

/** A9.3 stub — price list master row. Only the list itself exists for
 *  now (patient categories link to it); tariff line items land when
 *  the A9.3 page is built. */
class PriceList extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'active' => 'boolean',
        'display_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (PriceList $m) => $m->created_by ??= Auth::id());
        static::updating(fn (PriceList $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'price_list_branch')->withTimestamps();
    }

    public function patientCategories(): HasMany
    {
        return $this->hasMany(PatientCategory::class, 'default_price_list_id');
    }

    public function sponsors(): HasMany
    {
        return $this->hasMany(Sponsor::class, 'default_price_list_id');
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

    /** A list referenced by a category or a sponsor is in use. */
    public function usageCount(): int
    {
        return $this->patientCategories()->count() + $this->sponsors()->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }
}
