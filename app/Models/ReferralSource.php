<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A4.15 — Referral source master row: how the patient came to the
 *  hospital. */
class ReferralSource extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public const SOURCE_TYPES = ['self', 'facility', 'doctor', 'ngo', 'chw', 'police', 'other'];

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'active' => 'boolean',
        'requires_referral_document' => 'boolean',
        'display_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (ReferralSource $m) => $m->created_by ??= Auth::id());
        static::updating(fn (ReferralSource $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'referral_source_branch')->withTimestamps();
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
