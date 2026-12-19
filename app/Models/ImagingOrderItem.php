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

/** B5.8 — one study on a requisition. Status is the radiology
 *  pipeline: ordered → scheduled → performed → reported → approved |
 *  cancelled — the doctor writes ordered/cancelled, B7 owns the rest.
 *  `side` sharpens the region (left/right/bilateral); the stamped
 *  safety flags tell the radiographer what to check first. */
#[Fillable(['imaging_order_id', 'imaging_test_id', 'side', 'status', 'contrast_flag', 'pregnancy_flag', 'diagnosis_id', 'scheduled_for', 'scheduled_by', 'imaging_room_id', 'performed_by', 'performed_at', 'perform_note', 'pacs_study_uid', 'pacs_url', 'pacs_linked_at', 'cancelled_by', 'cancelled_at', 'cancelled_reason'])]
class ImagingOrderItem extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['ordered', 'scheduled', 'performed', 'reported', 'approved', 'cancelled'];

    public const SIDES = ['left', 'right', 'bilateral'];

    protected function casts(): array
    {
        return [
            'contrast_flag' => 'boolean',
            'pregnancy_flag' => 'boolean',
            'scheduled_for' => 'datetime',
            'performed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (ImagingOrderItem $m) => $m->created_by ??= Auth::id());
        static::updating(fn (ImagingOrderItem $m) => $m->updated_by = Auth::id());
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(ImagingOrder::class, 'imaging_order_id');
    }

    public function test(): BelongsTo
    {
        return $this->belongsTo(ImagingTest::class, 'imaging_test_id');
    }

    public function diagnosis(): BelongsTo
    {
        return $this->belongsTo(Diagnosis::class);
    }

    public function reports(): HasMany
    {
        return $this->hasMany(ImagingReport::class);
    }

    public function scheduledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'scheduled_by');
    }

    public function performedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(ImagingRoom::class, 'imaging_room_id');
    }

    public function contrastChecklist(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(ImagingContrastChecklist::class, 'imaging_order_item_id');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function isOrdered(): bool
    {
        return $this->status === 'ordered';
    }

    /** Still moving through the desk — not done, not cancelled. */
    public function isOpen(): bool
    {
        return ! in_array($this->status, ['approved', 'cancelled'], true);
    }

    /** The current report — highest version wins (C-5 chain head). */
    public function currentReport(): ?ImagingReport
    {
        return $this->reports()->orderByDesc('version')->first();
    }
}
