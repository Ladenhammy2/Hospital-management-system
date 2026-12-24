<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/** B8 — one stock-ledger line. Append-only: a wrong movement is fixed
 *  by a counter-movement, never an edit (I-1/D-7). Quantity is signed
 *  (+ in / − out). A master reason is mandatory on adjustment, return
 *  and write-off types (I-5); `approved_by` is set when the reason is
 *  flagged `requires_approval` (Z-4). */
#[Fillable([
    'store_id', 'drug_id', 'pharmacy_batch_id', 'type', 'quantity',
    'adjustment_reason_id', 'return_reason_id',
    'source_type', 'source_id', 'note', 'approved_by',
])]
class PharmacyStockMovement extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory;

    public const TYPES = [
        'receipt', 'issue', 'dispense', 'usage',
        'return_in', 'return_writeoff',
        'adjustment', 'transfer_out', 'transfer_in', 'expiry_writeoff',
        'supplier_return',
    ];

    public const OUT_TYPES = ['issue', 'dispense', 'usage', 'return_writeoff', 'adjustment', 'transfer_out', 'expiry_writeoff', 'supplier_return'];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (PharmacyStockMovement $m) => $m->created_by ??= Auth::id());
        static::updating(fn (PharmacyStockMovement $m) => $m->updated_by = Auth::id());
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function drug(): BelongsTo
    {
        return $this->belongsTo(Drug::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(PharmacyBatch::class, 'pharmacy_batch_id');
    }

    public function adjustmentReason(): BelongsTo
    {
        return $this->belongsTo(StockAdjustmentReason::class, 'adjustment_reason_id');
    }

    public function returnReason(): BelongsTo
    {
        return $this->belongsTo(StockReturnReason::class, 'return_reason_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
