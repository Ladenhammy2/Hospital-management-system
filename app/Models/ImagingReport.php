<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B7.3 — one report for one study line, versioned (C-5).
 *  Lifecycle: draft (the radiologist's working copy) → final
 *  (submitted for approval) → amended (superseded by a correction
 *  row, never edited in place). `approved_at` is the visibility
 *  gate — nothing is clinician-visible or printable until approved,
 *  and reported ≠ approved is enforced by the service (Z-4 SoD). */
#[Fillable(['imaging_order_item_id', 'version', 'amends_id', 'amendment_reason', 'status', 'technique', 'findings', 'impression', 'reported_by', 'reported_at', 'approved_by', 'approved_at', 'rejected_reason', 'notes'])]
class ImagingReport extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['draft', 'final', 'amended'];

    protected function casts(): array
    {
        return [
            'reported_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (ImagingReport $m) => $m->created_by ??= Auth::id());
        static::updating(fn (ImagingReport $m) => $m->updated_by = Auth::id());
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(ImagingOrderItem::class, 'imaging_order_item_id');
    }

    public function images(): HasMany
    {
        return $this->hasMany(ImagingReportImage::class);
    }

    /** The report this version corrects (C-5 chain backwards). */
    public function amends(): BelongsTo
    {
        return $this->belongsTo(ImagingReport::class, 'amends_id');
    }

    public function reportedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function isFinal(): bool
    {
        return $this->status === 'final';
    }

    /** Approved = the C-6 analogue — chart-visible and printable. */
    public function isApproved(): bool
    {
        return $this->approved_at !== null;
    }
}
