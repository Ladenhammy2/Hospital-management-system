<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B10.4 — a payment posted against a matched supplier invoice.
 *  Immutable once posted (F-1): mistakes reverse with a mandatory
 *  reason and a second user (Z-4), never update/delete. */
class SupplierPayment extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const METHODS = ['cash', 'bank', 'cheque', 'mobile'];
    public const REFERENCE_REQUIRED = ['bank', 'cheque', 'mobile'];

    public const STATUSES = ['posted', 'reversed'];

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected $casts = [
        'amount' => 'decimal:2',
        'paid_at' => 'datetime',
        'reversed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(fn (SupplierPayment $m) => $m->created_by ??= Auth::id());
        static::updating(fn (SupplierPayment $m) => $m->updated_by = Auth::id());
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SupplierInvoice::class, 'supplier_invoice_id');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function paidBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }
}
