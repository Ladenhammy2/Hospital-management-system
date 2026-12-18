<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Which batches a dispensed line actually drew from — the pick list.
 *  Drives both the stock movements and the return path; the unique
 *  (item, batch) index backstops the double-pick race (V-9). */
#[Fillable(['dispensation_item_id', 'pharmacy_batch_id', 'quantity', 'expires_at'])]
class DispensationItemBatch extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory;

    protected $table = 'dispensation_item_batches';

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:2',
            'expires_at' => 'date',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(DispensationItem::class, 'dispensation_item_id');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(PharmacyBatch::class, 'pharmacy_batch_id');
    }
}
