<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/** A8.12 — drug UoM conversions: 1 `uom_id` = `factor` × the drug's
 *  `base_uom_id` stock-keeping unit (1 box = 30 tabs). Stock-ops
 *  math resolves through `Drug::toBaseQty`. */
class DrugUomConversion extends Model
{
    use BelongsToCompany, HasFactory;

    protected $guarded = ['id', 'company_id'];

    protected $casts = ['factor' => 'decimal:4'];

    protected static function booted(): void
    {
        static::creating(fn (DrugUomConversion $m) => $m->created_by ??= Auth::id());
        static::updating(fn (DrugUomConversion $m) => $m->updated_by = Auth::id());
    }

    public function drug(): BelongsTo
    {
        return $this->belongsTo(Drug::class);
    }

    public function uom(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'uom_id');
    }
}
