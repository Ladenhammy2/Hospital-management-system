<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/** B10.11 settlement leg — return credit applied against a supplier
 *  invoice. Append-only facts (the remittance-allocation shape): the
 *  invoice's balance due subtracts them, the return's open credit
 *  subtracts them. Undo is a new leg, not an edit. */
class SupplierCreditApplication extends Model
{
    use BelongsToBranch, BelongsToCompany;

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    protected static function booted(): void
    {
        static::creating(fn (SupplierCreditApplication $m) => $m->created_by ??= Auth::id());
    }

    public function return(): BelongsTo
    {
        return $this->belongsTo(SupplierReturn::class, 'supplier_return_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SupplierInvoice::class, 'supplier_invoice_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
