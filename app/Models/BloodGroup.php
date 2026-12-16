<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/**
 * A4.4 — Blood group master row. abo_group/rh_factor describe the
 * group; the blood_group_links pivot carries the self-referencing
 * "can receive from / can donate to" matrix for the blood bank.
 */
class BloodGroup extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'active' => 'boolean',
        'display_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (BloodGroup $m) => $m->created_by ??= Auth::id());
        static::updating(fn (BloodGroup $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'blood_group_branch')->withTimestamps();
    }

    /** Groups this one can receive blood from. withPivotValue scopes
     *  reads AND stamps kind on attach/sync. */
    public function receiveFrom(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'blood_group_links', 'blood_group_id', 'related_id')
            ->withPivotValue('kind', 'receive_from')->withTimestamps();
    }

    /** Groups this one can donate blood to. */
    public function donateTo(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'blood_group_links', 'blood_group_id', 'related_id')
            ->withPivotValue('kind', 'donate_to')->withTimestamps();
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

    /** B1.1 hook: patient references plug in here when patients exist. */
    public function usageCount(): int
    {
        return 0;
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }
}
