<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B6.1–B6.4 — one physical tube on the bench. `accession_number` is
 *  the D-10 LAB- identity the barcode/label carries; status tracks the
 *  tube (collected → received | rejected) while each covered item's
 *  own status mirrors the same step on the order side.
 *  A rejected sample keeps its reason + who — the covered items roll
 *  back to `ordered` and wait for a fresh draw. */
#[Fillable(['accession_number', 'lab_order_id', 'specimen_type_id', 'container_id', 'collection_method_id', 'status', 'collected_by', 'collected_at', 'received_by', 'received_at', 'rejected_by', 'rejected_at', 'rejection_reason_id', 'rejection_note'])]
class LabSample extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['collected', 'received', 'rejected'];

    protected function casts(): array
    {
        return [
            'collected_at' => 'datetime',
            'received_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (LabSample $m) => $m->created_by ??= Auth::id());
        static::updating(fn (LabSample $m) => $m->updated_by = Auth::id());
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(LabOrder::class, 'lab_order_id');
    }

    /** The order items this draw covers (each pivot row = one attempt —
     *  an item recollected after rejection appears on two samples). */
    public function items(): BelongsToMany
    {
        return $this->belongsToMany(LabOrderItem::class, 'lab_sample_items')
            ->withTimestamps();
    }

    public function specimenType(): BelongsTo
    {
        return $this->belongsTo(SpecimenType::class);
    }

    public function container(): BelongsTo
    {
        return $this->belongsTo(SpecimenContainer::class, 'container_id');
    }

    public function collectionMethod(): BelongsTo
    {
        return $this->belongsTo(CollectionMethod::class);
    }

    public function collectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'collected_by');
    }

    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function rejectionReason(): BelongsTo
    {
        return $this->belongsTo(RejectionReason::class);
    }

    public function isCollected(): bool
    {
        return $this->status === 'collected';
    }

    public function isReceived(): bool
    {
        return $this->status === 'received';
    }

    public function isRejected(): bool
    {
        return $this->status === 'rejected';
    }

    /** A tube can be refused until result work starts on its items. */
    public function canReject(): bool
    {
        return ! $this->isRejected()
            && ! $this->items()->whereIn('status', ['resulted', 'verified'])->exists();
    }
}
