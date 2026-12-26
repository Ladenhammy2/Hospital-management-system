<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B6.11 — a send-out tracked over an order item: the sample rides
 *  to an outside laboratory and the paper/portal result comes back
 *  for keying through B6.5. Status: sent → received | cancelled.
 *  The item's own pipeline status is untouched — the referral is a
 *  tracking record, not a stage. */
#[Fillable(['lab_order_item_id', 'external_lab_id', 'referred_to', 'reference', 'sent_by', 'sent_at', 'expected_back_on', 'status', 'received_by', 'received_at', 'result_summary', 'cancelled_by', 'cancelled_at', 'cancelled_reason', 'notes'])]
class LabReferral extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'expected_back_on' => 'date',
            'received_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (LabReferral $m) => $m->created_by ??= Auth::id());
        static::updating(fn (LabReferral $m) => $m->updated_by = Auth::id());
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(LabOrderItem::class, 'lab_order_item_id');
    }

    /** A6.18 — the master row this send-out targeted. `referred_to`
     *  stays the snapshot (name at send time — survives the lab's
     *  rename/deactivation); the FK makes tracking aggregable. */
    public function externalLab(): BelongsTo
    {
        return $this->belongsTo(ExternalLab::class);
    }

    public function sentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function isSent(): bool
    {
        return $this->status === 'sent';
    }

    public function isOverdue(): bool
    {
        return $this->status === 'sent'
            && $this->expected_back_on !== null
            && $this->expected_back_on->isPast();
    }
}
