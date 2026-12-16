<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A3.9 — Qualification type: the credential category a staff record
 *  tags (MBBS, RN, BPharm…). `level` is the education tier used for
 *  sorting and reporting. */
#[Fillable([
    'code', 'name', 'description', 'level', 'display_order', 'active',
])]
class QualificationType extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public const LEVELS = ['certificate', 'diploma', 'degree', 'masters', 'doctorate'];

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'qualification_type_branch')->withTimestamps();
    }

    protected static function booted(): void
    {
        static::creating(fn (QualificationType $m) => $m->created_by ??= Auth::id());
        static::updating(fn (QualificationType $m) => $m->updated_by = Auth::id());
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

    /** In-use = staff credential records citing this type — they join
     *  the count when staff qualifications land (D-7). */
    public function usageCount(): int
    {
        return 0;
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }

    public function levelLabel(): ?string
    {
        return $this->level ? ucfirst($this->level) : null;
    }
}
