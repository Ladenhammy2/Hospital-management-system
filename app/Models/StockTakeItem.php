<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** B10.10 — one counted line of a stock take: a store batch's frozen
 *  system_qty vs what the counter found (counted_qty). variance_qty
 *  (counted − system) is stamped at submit; `posted` flips when the
 *  approval writes its adjustment movement. pharmacy_batch_id is null
 *  for stock found on the shelf that the ledger doesn't know — the
 *  batch is created at approval (provenance, I-2). */
class StockTakeItem extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'system_qty' => 'decimal:2',
        'counted_qty' => 'decimal:2',
        'variance_qty' => 'decimal:2',
        'expires_at' => 'date',
        'posted' => 'boolean',
    ];

    public function take(): BelongsTo
    {
        return $this->belongsTo(StockTake::class, 'stock_take_id');
    }

    public function drug(): BelongsTo
    {
        return $this->belongsTo(Drug::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(PharmacyBatch::class, 'pharmacy_batch_id');
    }
}
