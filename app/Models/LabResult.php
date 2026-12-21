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

/** B6.5–B6.7 — one result for one order line, versioned (C-5).
 *  Lifecycle: preliminary (the tech's working copy) → final
 *  (validated, entered ≠ validated — SoD) → amended (superseded by a
 *  correction row, never edited in place). `released_at` is the C-6
 *  gate — nothing is clinician-visible or printable until released. */
#[Fillable(['lab_order_item_id', 'version', 'amends_id', 'amendment_reason', 'status', 'entered_by', 'entered_at', 'validated_by', 'validated_at', 'released_by', 'released_at', 'notes'])]
class LabResult extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['preliminary', 'final', 'amended'];

    public const FLAGS = ['normal', 'low', 'high', 'critical_low', 'critical_high'];

    protected function casts(): array
    {
        return [
            'entered_at' => 'datetime',
            'validated_at' => 'datetime',
            'released_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (LabResult $m) => $m->created_by ??= Auth::id());
        static::updating(fn (LabResult $m) => $m->updated_by = Auth::id());
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(LabOrderItem::class, 'lab_order_item_id');
    }

    public function values(): HasMany
    {
        return $this->hasMany(LabResultValue::class);
    }

    /** The result this version corrects (C-5 chain backwards). */
    public function amends(): BelongsTo
    {
        return $this->belongsTo(LabResult::class, 'amends_id');
    }

    public function enteredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entered_by');
    }

    public function validatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    public function releasedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }

    public function isPreliminary(): bool
    {
        return $this->status === 'preliminary';
    }

    public function isFinal(): bool
    {
        return $this->status === 'final';
    }

    public function isReleased(): bool
    {
        return $this->released_at !== null;
    }

    /** Any value flagged outside the normal band. */
    public function hasAbnormalValues(): bool
    {
        return $this->values()->where('flag', '!=', 'normal')->exists();
    }
}
