<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/** One invoice line. `unit_price`/`total` are snapshots taken at post
 *  time — later price edits never rewrite a posted charge. Lines are
 *  immutable: there is no update route for them. `price_unresolved`
 *  flags a line that posted at 0.00 because no approved price existed —
 *  billing reconciles it later, medication handover is never blocked. */
#[Fillable([
    'invoice_id', 'description', 'quantity', 'unit_price', 'total',
    'source_type', 'source_id', 'drug_id', 'service_item_id', 'billing_tag',
    'package_id', 'price_unresolved',
])]
class InvoiceItem extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory;

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'total' => 'decimal:2',
            'price_unresolved' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (InvoiceItem $m) => $m->created_by ??= Auth::id());
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function serviceItem(): BelongsTo
    {
        return $this->belongsTo(ServiceItem::class);
    }
}
