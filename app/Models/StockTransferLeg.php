<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One transfer leg per source-batch pick — the physical unit that
 *  moves. `batch_no`/`expires_at`/`unit_cost` carry the batch identity
 *  and cost across stores (I-2 consistency is re-verified at receive
 *  by the destination's find-or-create). */
class StockTransferLeg extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'date',
            'unit_cost' => 'decimal:4',
            'qty_dispatched' => 'decimal:3',
            'qty_received' => 'decimal:3',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(StockTransferItem::class, 'stock_transfer_item_id');
    }

    public function sourceBatch(): BelongsTo
    {
        return $this->belongsTo(PharmacyBatch::class, 'source_pharmacy_batch_id');
    }

    public function destinationBatch(): BelongsTo
    {
        return $this->belongsTo(PharmacyBatch::class, 'destination_pharmacy_batch_id');
    }

    public function shortageReason(): BelongsTo
    {
        return $this->belongsTo(StockAdjustmentReason::class, 'shortage_reason_id');
    }
}
