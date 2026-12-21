<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B10.2 — the supplier commitment. draft → pending_approval →
 *  approved → sent → part_received → received → closed | cancelled.
 *  `total` is derived from lines (F-10); approval is Z-4 (different
 *  user) gated by the B10.2 limit_value (Z-5). */
class PurchaseOrder extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = [
        'draft', 'pending_approval', 'approved', 'sent',
        'part_received', 'received', 'closed', 'cancelled',
    ];

    /** Statuses a GRN may still post against. */
    public const RECEIVABLE = ['approved', 'sent', 'part_received'];

    /** Statuses whose document may be emailed to the supplier. */
    public const EMAILABLE = ['approved', 'sent', 'part_received', 'received'];

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected $casts = [
        'expected_on' => 'date',
        'total' => 'decimal:2',
        'approved_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'printed_count' => 'integer',
        'emailed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(fn (PurchaseOrder $m) => $m->created_by ??= Auth::id());
        static::updating(fn (PurchaseOrder $m) => $m->updated_by = Auth::id());
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function requisition(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequisition::class, 'purchase_requisition_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    public function grns(): HasMany
    {
        return $this->hasMany(GoodsReceivedNote::class);
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function isReceivable(): bool
    {
        return in_array($this->status, self::RECEIVABLE, true);
    }
}
