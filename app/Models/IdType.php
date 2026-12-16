<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A4.13 — ID type master row: identity documents accepted at
 *  registration. format_pattern validates the number; must_be_unique
 *  blocks the same ID on two patients. */
class IdType extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $table = 'id_types';

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'active' => 'boolean',
        'has_expiry' => 'boolean',
        'must_be_unique' => 'boolean',
        'accepted_for_insurance' => 'boolean',
        'display_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (IdType $m) => $m->created_by ??= Auth::id());
        static::updating(fn (IdType $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'id_type_branch')->withTimestamps();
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

    /** B1.1 hook: patient-ID references plug in here when patients exist. */
    public function usageCount(): int
    {
        return 0;
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }
}
