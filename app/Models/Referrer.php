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

/** A4.16 — Referring facility / doctor master row. type discriminates
 *  facility vs doctor; parent_id links a doctor to their facility. */
class Referrer extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public const TYPES = ['facility', 'doctor'];
    public const FACILITY_LEVELS = ['hospital', 'health_centre', 'clinic', 'pharmacy', 'laboratory', 'other'];

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'active' => 'boolean',
        'display_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (Referrer $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Referrer $m) => $m->updated_by = Auth::id());
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Referrer::class, 'parent_id');
    }

    /** A3.3 link — replaces the legacy free-text `specialty` column
     *  (kept for history). */
    public function specialtyRef(): BelongsTo
    {
        return $this->belongsTo(Specialty::class, 'specialty_id');
    }

    public function doctors(): HasMany
    {
        return $this->hasMany(Referrer::class, 'parent_id');
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'referrer_branch')->withTimestamps();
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

    /** A facility with linked doctors cannot be deleted. */
    public function usageCount(): int
    {
        return $this->doctors()->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }
}
