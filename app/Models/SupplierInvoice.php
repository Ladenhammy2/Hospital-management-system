<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B10.4 — the supplier's invoice entered for the I-7 three-way match
 *  (PO qty/price ↔ GRN received ↔ invoiced). Status: pending_match →
 *  matched | variance (needs a B10.4 approve sign-off) → paid.
 *  The pay-out leg itself lands with B9.8-era AP work. */
class SupplierInvoice extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['pending_match', 'matched', 'variance', 'paid', 'cancelled'];

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected $casts = [
        'invoice_date' => 'date',
        'total' => 'decimal:2',
        'paid_total' => 'decimal:2',
        'match_detail' => 'array',
        'confirmed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(fn (SupplierInvoice $m) => $m->created_by ??= Auth::id());
        static::updating(fn (SupplierInvoice $m) => $m->updated_by = Auth::id());
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SupplierInvoiceItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SupplierPayment::class, 'supplier_invoice_id');
    }

    /** B10.11 — return-credit legs applied against this bill. */
    public function creditApplications(): HasMany
    {
        return $this->hasMany(SupplierCreditApplication::class, 'supplier_invoice_id');
    }

    /** Supplier-return credit already offset against this bill —
     *  derived from legs, never typed (F-10). */
    public function appliedCredit(): float
    {
        return round((float) $this->creditApplications()->sum('amount'), 2);
    }

    /** Outstanding balance — derived from posted payments AND applied
     *  return credit (F-10): a dispatched B10.11 return legitimately
     *  reduces what we owe the supplier. */
    public function balanceDue(): float
    {
        return round((float) $this->total - (float) $this->paid_total - $this->appliedCredit(), 2);
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }
}
