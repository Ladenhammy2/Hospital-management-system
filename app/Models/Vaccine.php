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

/** A5.13 — Immunisation / Vaccine catalogue: antigens and their
 *  course schedules. `doses_in_schedule` × `min_interval_days` drive
 *  the vaccination card's dose cells and next-due dates (B5.15). */
class Vaccine extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'active' => 'boolean',
        'display_order' => 'integer',
        'doses_in_schedule' => 'integer',
        'min_interval_days' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (Vaccine $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Vaccine $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'vaccine_branch')->withTimestamps();
    }

    /** Dropdown feeds: unrestricted rows + rows granted to the
     *  facility — the standard master forBranch contract (S-7). */
    public function scopeForBranch(Builder $query, ?int $branchId): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereDoesntHave('facilities')
            ->when($branchId, fn (Builder $s) => $s->orWhereHas(
                'facilities', fn (Builder $f) => $f->where('branches.id', $branchId)
            ))
        );
    }

    public function vaccinations(): HasMany
    {
        return $this->hasMany(Vaccination::class);
    }

    /** Delete guard — a vaccine once recorded stays (D-7). */
    public function isInUse(): bool
    {
        return $this->vaccinations()->exists();
    }
}
