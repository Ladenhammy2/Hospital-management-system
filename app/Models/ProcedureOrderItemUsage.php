<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B4.10 — the usage receipt: what a performed line actually consumed.
 *  One row per (item, drug); the ledger legs it posts carry
 *  `source_type=procedure_order_item` + this item's id (I-1). Rows are
 *  written once at `complete` and corrected while the item stays
 *  `done` — frozen at `documented` when the record submits. */
#[Fillable(['procedure_order_item_id', 'drug_id', 'qty_used', 'stock_short'])]
class ProcedureOrderItemUsage extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    protected function casts(): array
    {
        return [
            'qty_used' => 'decimal:3',
            'stock_short' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (ProcedureOrderItemUsage $m) => $m->created_by ??= Auth::id());
        static::updating(fn (ProcedureOrderItemUsage $m) => $m->updated_by = Auth::id());
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(ProcedureOrderItem::class, 'procedure_order_item_id');
    }

    public function drug(): BelongsTo
    {
        return $this->belongsTo(Drug::class);
    }
}
