<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** One return line — the drug + batch + qty going back, the cost paid
 *  (D-8), the I-5 reason, and the outward movement it produced at
 *  dispatch. `grn_item_id` anchors the line to the receipt that
 *  brought the goods in: provenance and the returnable cap
 *  (received − already returned) both come from it. */
class SupplierReturnItem extends Model
{
    use SoftDeletes;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'unit_cost' => 'decimal:4',
            'line_value' => 'decimal:2',
        ];
    }

    public function return(): BelongsTo
    {
        return $this->belongsTo(SupplierReturn::class, 'supplier_return_id');
    }

    public function grnItem(): BelongsTo
    {
        return $this->belongsTo(GrnItem::class, 'grn_item_id');
    }

    public function drug(): BelongsTo
    {
        return $this->belongsTo(Drug::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(PharmacyBatch::class, 'pharmacy_batch_id');
    }

    public function reason(): BelongsTo
    {
        return $this->belongsTo(StockAdjustmentReason::class, 'adjustment_reason_id');
    }

    public function movement(): BelongsTo
    {
        return $this->belongsTo(PharmacyStockMovement::class, 'pharmacy_stock_movement_id');
    }
}
