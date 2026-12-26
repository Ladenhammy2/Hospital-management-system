<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A6.15 — interpretation boilerplate: section-bound or generic
 *  conclusion text the result-entry desk copies into
 *  `lab_results.notes` (snapshot — editing never rewrites a
 *  verified result). */
class LabInterpretationTemplate extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    protected $casts = ['active' => 'boolean', 'display_order' => 'integer'];

    protected static function booted(): void
    {
        static::creating(fn (LabInterpretationTemplate $m) => $m->created_by ??= Auth::id());
        static::updating(fn (LabInterpretationTemplate $m) => $m->updated_by = Auth::id());
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(LabSection::class, 'lab_section_id');
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'lab_interpretation_template_branch',
            'lab_interpretation_template_id', 'branch_id')->withTimestamps();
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

    /** Never load-bearing — templates snapshot their text into the
     *  result; deleting one can't break a signed report. */
    public function isInUse(): bool
    {
        return false;
    }
}
