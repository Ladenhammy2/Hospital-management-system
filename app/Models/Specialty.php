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

/** A3.3 — Specialty / sub-specialty: a 2-level self-parenting tree
 *  (General Medicine → Cardiology). Doctors are booked by specialty;
 *  referrers and doctor profiles link here. */
#[Fillable([
    'code', 'name', 'description', 'level', 'parent_id',
    'display_order', 'active',
])]
class Specialty extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public const LEVELS = ['specialty', 'sub_specialty'];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Specialty::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Specialty::class, 'parent_id');
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'specialty_branch')->withTimestamps();
    }

    protected static function booted(): void
    {
        static::creating(fn (Specialty $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Specialty $m) => $m->updated_by = Auth::id());
    }

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    public function scopeLevel(Builder $query, string $level): Builder
    {
        return $query->where('level', $level);
    }

    /** Ancestor chain root-first: [{id,name,level}] for crumbs/path. */
    public function ancestors(): array
    {
        $chain = [];
        $cur = $this->parent;

        while ($cur) {
            array_unshift($chain, ['id' => $cur->id, 'name' => $cur->name, 'level' => $cur->level]);
            $cur = $cur->parent;
        }

        return $chain;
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

    /** In-use = sub-specialties, doctor profiles or referrers pointing
     *  here — deactivate instead (D-7). Counted outside the branch
     *  scope so a reference hidden by facility scoping can't dangle. */
    public function usageCount(): int
    {
        return $this->children()->count()
            + DoctorProfile::withoutGlobalScopes()
                ->where(fn ($q) => $q->where('specialty_id', $this->id)
                    ->orWhere('sub_specialty_id', $this->id))->count()
            + Referrer::withoutGlobalScopes()
                ->where('specialty_id', $this->id)->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }
}
