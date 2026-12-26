<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/** Contrast pre-checklist (radiology phase-2, C-2 hardening) — one
 *  row per study line on a contrast procedure: the radiographer
 *  verifies allergy history, renal function and consent BEFORE the
 *  injection. `perform` refuses a contrast study without a completed
 *  checklist — the gate lives in ImagingReportService. */
#[Fillable(['imaging_order_item_id', 'contrast_agent_id', 'dose', 'allergy_checked', 'renal_function_checked', 'consent_obtained', 'notes', 'completed_by', 'completed_at'])]
class ImagingContrastChecklist extends Model
{
    use BelongsToBranch, BelongsToCompany;

    public const GATES = ['allergy_checked', 'renal_function_checked', 'consent_obtained'];

    protected function casts(): array
    {
        return [
            'allergy_checked' => 'boolean',
            'renal_function_checked' => 'boolean',
            'consent_obtained' => 'boolean',
            'completed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (ImagingContrastChecklist $m) => $m->created_by ??= Auth::id());
        static::updating(fn (ImagingContrastChecklist $m) => $m->updated_by = Auth::id());
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(ImagingOrderItem::class, 'imaging_order_item_id');
    }

    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    /** A7.5 — the agent recorded as administered (+ `dose`). */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(ContrastAgent::class, 'contrast_agent_id');
    }

    /** Every gate ticked = the study may proceed. */
    public function isComplete(): bool
    {
        return $this->allergy_checked
            && $this->renal_function_checked
            && $this->consent_obtained;
    }
}
