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

/** A6.2 — laboratory sections (hematology, biochemistry, microbiology…).
 *  Beyond grouping, sections are the lab technologist's S-3 data scope:
 *  orders reach a technologist by the section their tests sit in. */
class LabSection extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'active' => 'boolean',
        'display_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (LabSection $m) => $m->created_by ??= Auth::id());
        static::updating(fn (LabSection $m) => $m->updated_by = Auth::id());
        static::created(fn (LabSection $m) => \App\Support\AdminAccess::attachAdmins($m));
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'lab_section_branch')->withTimestamps();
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

    /** §3.2 phase-2 — bench users scoped to this section (same
     *  shape as ImagingModality::assignedUsers / Store::users). */
    public function assignedUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'lab_section_user')->withTimestamps();
    }

    public function labTests(): HasMany
    {
        return $this->hasMany(LabTest::class);
    }

    public function usageCount(): int
    {
        return $this->labTests()->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }
}
