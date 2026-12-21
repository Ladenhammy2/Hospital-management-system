<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/** B6.12 — one ledger line: receipt (+), usage (−), or a reasoned
 *  adjustment (±). Rows are append-only — a wrong movement is fixed
 *  by a counter-movement, never an edit (I-1/D-7). `reason` is
 *  mandatory on usage and adjustment (I-5). */
#[Fillable(['lab_reagent_id', 'type', 'quantity', 'batch_no', 'expires_at', 'reason', 'lab_order_item_id'])]
class LabStockMovement extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory;

    public const TYPES = ['receipt', 'usage', 'adjustment'];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'expires_at' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (LabStockMovement $m) => $m->created_by ??= Auth::id());
        static::updating(fn (LabStockMovement $m) => $m->updated_by = Auth::id());
    }

    public function reagent(): BelongsTo
    {
        return $this->belongsTo(LabReagent::class, 'lab_reagent_id');
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(LabOrderItem::class, 'lab_order_item_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
