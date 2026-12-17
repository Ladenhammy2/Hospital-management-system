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

/** B5.8 — the imaging requisition on an encounter (D-2). Doctor-side
 *  status is ordered | cancelled; the radiology pipeline (scheduled →
 *  performed → reported → approved) lives on the items and is owned
 *  by B7. C-9: ordering clinician stamped. */
#[Fillable(['encounter_id', 'ordered_by', 'ordered_at', 'status', 'priority', 'clinical_note', 'cancelled_by', 'cancelled_at', 'cancelled_reason'])]
class ImagingOrder extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const PRIORITIES = ['routine', 'urgent', 'stat'];

    protected function casts(): array
    {
        return [
            'ordered_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (ImagingOrder $m) => $m->created_by ??= Auth::id());
        static::updating(fn (ImagingOrder $m) => $m->updated_by = Auth::id());
    }

    public function encounter(): BelongsTo
    {
        return $this->belongsTo(Encounter::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(ImagingOrderItem::class);
    }

    public function orderedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ordered_by');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function isOrdered(): bool
    {
        return $this->status === 'ordered';
    }

    /** Every line still pre-scheduling — the whole order can withdraw. */
    public function allItemsPending(): bool
    {
        return $this->items()->whereNotIn('status', ['ordered', 'cancelled'])->doesntExist();
    }
}
