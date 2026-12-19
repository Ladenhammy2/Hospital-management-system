<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B10.3 line — what physically arrived for a PO item: batch_no,
 *  expiry, accepted vs rejected qty (with reason), the cost paid, and
 *  the stock movement it produced — the GRN→ledger provenance link. */
class GrnItem extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected $casts = [
        'expires_at' => 'date',
        'qty_ordered' => 'decimal:3',
        'qty_received' => 'decimal:3',
        'qty_rejected' => 'decimal:3',
        'unit_cost' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::creating(fn (GrnItem $m) => $m->created_by ??= Auth::id());
    }

    public function note(): BelongsTo
    {
        return $this->belongsTo(GoodsReceivedNote::class, 'goods_received_note_id');
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderItem::class, 'purchase_order_item_id');
    }

    public function drug(): BelongsTo
    {
        return $this->belongsTo(Drug::class);
    }

    public function movement(): BelongsTo
    {
        return $this->belongsTo(PharmacyStockMovement::class, 'pharmacy_stock_movement_id');
    }
}
