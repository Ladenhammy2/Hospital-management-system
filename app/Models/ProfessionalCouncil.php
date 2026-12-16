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

/** A3.10 — Professional council / registration body (medical council,
 *  nursing council, pharmacy board…). Doctor profiles (A3.4) cite one
 *  together with their registration number. */
#[Fillable([
    'code', 'name', 'description', 'profession',
    'display_order', 'active',
])]
class ProfessionalCouncil extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public const PROFESSIONS = [
        'medical', 'nursing', 'pharmacy', 'allied_health', 'dental', 'other',
    ];

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'professional_council_branch')->withTimestamps();
    }

    protected static function booted(): void
    {
        static::creating(fn (ProfessionalCouncil $m) => $m->created_by ??= Auth::id());
        static::updating(fn (ProfessionalCouncil $m) => $m->updated_by = Auth::id());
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

    /** In-use = doctor profiles citing this registration body. */
    public function usageCount(): int
    {
        return DoctorProfile::withoutGlobalScopes()
            ->where('council_id', $this->id)->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }

    public function professionLabel(): ?string
    {
        return $this->profession ? ucwords(str_replace('_', ' ', $this->profession)) : null;
    }
}
