<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B6.12 — a consumable the bench stocks (reagent, control, stain…).
 *  The on-hand balance is DERIVED from lab_stock_movements (I-1) —
 *  never stored on this row. Stock is branch-owned. */
#[Fillable(['code', 'name', 'unit_of_measure_id', 'reorder_level', 'active'])]
class LabReagent extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'reorder_level' => 'decimal:3',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (LabReagent $m) => $m->created_by ??= Auth::id());
        static::updating(fn (LabReagent $m) => $m->updated_by = Auth::id());
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'unit_of_measure_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(LabStockMovement::class, 'lab_reagent_id');
    }

    /** I-1 — the ledger is the truth; balances are sums, never edits. */
    public function balance(): float
    {
        return (float) $this->movements()->sum('quantity');
    }

    public function isLow(): bool
    {
        return $this->reorder_level !== null
            && $this->balance() <= (float) $this->reorder_level;
    }
}
