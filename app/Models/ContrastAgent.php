<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A7.5 — the contrast-agent vocabulary: named agents with a class
 *  (iodinated | gadolinium | barium | other) the order-time allergy
 *  matcher binds to, a study's default pick on `imaging_tests`, and
 *  the administered agent + dose recorded on the pre-perform
 *  checklist (C-2). */
class ContrastAgent extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public const TYPES = ['iodinated', 'gadolinium', 'barium', 'other'];

    protected $guarded = ['id', 'company_id'];

    protected $casts = ['active' => 'boolean', 'display_order' => 'integer'];

    protected static function booted(): void
    {
        static::creating(fn (ContrastAgent $m) => $m->created_by ??= Auth::id());
        static::updating(fn (ContrastAgent $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'contrast_agent_branch')->withTimestamps();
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

    /** In use = a study defaults to it or a checklist recorded it —
     *  deactivate instead (D-7). */
    public function isInUse(): bool
    {
        return ImagingTest::where('contrast_agent_id', $this->id)->exists()
            || ImagingContrastChecklist::where('contrast_agent_id', $this->id)->exists();
    }
}
