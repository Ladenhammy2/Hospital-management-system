<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B10.7 — the custody-handoff document between two stores.
 *  draft → dispatched (source decremented, FEFO legs) →
 *  received | part_received (destination credited; shortages are
 *  reasoned write-offs at destination). Cancellable while draft. */
class StockTransfer extends Model
{
    use BelongsToBranch, BelongsToCompany, SoftDeletes;

    public const STATUSES = ['draft', 'dispatched', 'received', 'part_received', 'cancelled'];

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected function casts(): array
    {
        return [
            'dispatched_at' => 'datetime',
            'received_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (StockTransfer $m) => $m->created_by ??= Auth::id());
        static::updating(fn (StockTransfer $m) => $m->updated_by = Auth::id());
    }

    public function sourceStore(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'source_store_id');
    }

    public function destinationStore(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'destination_store_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockTransferItem::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function dispatchedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dispatched_by');
    }

    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }
}
