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

/** A6.6 — units of measure (g/dL, mmol/L, x10^9/L…). `name` is the
 *  display suffix printed beside a result value; `description` the
 *  full name. Parameters point here so every value carries its unit. */
class UnitOfMeasure extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $table = 'units_of_measure';

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'active' => 'boolean',
        'display_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (UnitOfMeasure $m) => $m->created_by ??= Auth::id());
        static::updating(fn (UnitOfMeasure $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'unit_of_measure_branch')->withTimestamps();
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

    public function parameters(): HasMany
    {
        return $this->hasMany(LabTestParameter::class);
    }

    public function usageCount(): int
    {
        return $this->parameters()->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }
}
