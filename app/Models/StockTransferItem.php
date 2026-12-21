<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One transfer line per drug; qty rollups land at dispatch/receive. */
class StockTransferItem extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'qty_requested' => 'decimal:3',
            'qty_dispatched' => 'decimal:3',
            'qty_received' => 'decimal:3',
        ];
    }

    public function transfer(): BelongsTo
    {
        return $this->belongsTo(StockTransfer::class, 'stock_transfer_id');
    }

    public function drug(): BelongsTo
    {
        return $this->belongsTo(Drug::class);
    }

    public function legs(): HasMany
    {
        return $this->hasMany(StockTransferLeg::class);
    }

    public function shortageQty(): float
    {
        return max(0.0, (float) $this->qty_dispatched - (float) $this->qty_received);
    }
}
