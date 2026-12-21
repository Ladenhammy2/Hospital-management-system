<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/** I-10 — the controlled-drug register: one append-only row per
 *  controlled movement with the batch's running balance. No update or
 *  delete routes exist for this table; reconciliation variances are
 *  posted as adjustment movements, which register their own rows. */
#[Fillable([
    'store_id', 'drug_id', 'pharmacy_batch_id', 'dispensation_item_id',
    'pharmacy_stock_movement_id', 'patient_id', 'prescriber_id',
    'pharmacist_id', 'witness_id', 'type', 'quantity', 'balance_after', 'note',
])]
class ControlledDrugRegister extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory;

    protected $table = 'controlled_drug_register';

    public const TYPES = ['dispense', 'return_in', 'adjustment'];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:2',
            'balance_after' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (ControlledDrugRegister $m) => $m->created_by ??= Auth::id());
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

    public function dispensationItem(): BelongsTo
    {
        return $this->belongsTo(DispensationItem::class, 'dispensation_item_id');
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function prescriber(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prescriber_id');
    }

    public function pharmacist(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pharmacist_id');
    }

    public function witness(): BelongsTo
    {
        return $this->belongsTo(User::class, 'witness_id');
    }
}
