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

/** A7.4 — a report template: boilerplate for the technique/findings/
 *  impression sections, optionally bound to a modality. Dictation
 *  copies the text into the draft; the report keeps no FK, so edits
 *  here never rewrite signed history. */
class ImagingReportTemplate extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'active' => 'boolean',
        'display_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (ImagingReportTemplate $m) => $m->created_by ??= Auth::id());
        static::updating(fn (ImagingReportTemplate $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'imaging_report_template_branch')->withTimestamps();
    }

    public function modality(): BelongsTo
    {
        return $this->belongsTo(ImagingModality::class, 'imaging_modality_id');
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

    /** Offered on this study: the template's modality matches the
     *  item's, or the template is modality-free (the generic set). */
    public function scopeForModality(Builder $query, ?int $modalityId): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereNull('imaging_modality_id')
            ->when($modalityId, fn (Builder $s) => $s->orWhere('imaging_modality_id', $modalityId))
        );
    }

    /** Reports copy boilerplate — nothing references the row back. */
    public function isInUse(): bool
    {
        return false;
    }
}
