<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B10.2 line — drug, qty, agreed unit_price; `received_qty` rolls up
 *  from posted GRNs and drives the PO's received status. */
class PurchaseOrderItem extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected $casts = [
        'quantity' => 'decimal:3',
        'unit_price' => 'decimal:2',
        'line_total' => 'decimal:2',
        'received_qty' => 'decimal:3',
    ];

    protected static function booted(): void
    {
        static::creating(fn (PurchaseOrderItem $m) => $m->created_by ??= Auth::id());
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    public function drug(): BelongsTo
    {
        return $this->belongsTo(Drug::class);
    }

    public function openQty(): float
    {
        return max(0.0, (float) $this->quantity - (float) $this->received_qty);
    }
}
