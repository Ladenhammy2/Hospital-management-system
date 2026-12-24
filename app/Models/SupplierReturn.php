<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B10.11 — goods handed back to the supplier. draft → dispatched
 *  (batch-pinned outward legs post, credit_total crystallises — Z-4:
 *  the dispatcher is never the creator, B10.11S overrides); a draft
 *  cancels with a reason, a dispatched return is permanent (goods
 *  physically left — a coming-back is a new GRN, F-1). The credit is
 *  a claim on the supplier: settled by application legs against his
 *  invoices, a refund stamp, or a write-off. */
class SupplierReturn extends Model
{
    use BelongsToBranch, BelongsToCompany, SoftDeletes;

    public const STATUSES = ['draft', 'dispatched', 'cancelled'];

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected function casts(): array
    {
        return [
            'dispatched_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'refunded_at' => 'datetime',
            'writtenoff_at' => 'datetime',
            'credit_total' => 'decimal:2',
            'refund_amount' => 'decimal:2',
            'writeoff_amount' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (SupplierReturn $m) => $m->created_by ??= Auth::id());
        static::updating(fn (SupplierReturn $m) => $m->updated_by = Auth::id());
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SupplierReturnItem::class);
    }

    public function creditApplications(): HasMany
    {
        return $this->hasMany(SupplierCreditApplication::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function dispatchedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dispatched_by');
    }

    public function refundedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'refunded_by');
    }

    public function writtenoffBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'writtenoff_by');
    }

    /** Credit already applied to supplier invoices — derived from
     *  legs, never typed (F-10). */
    public function appliedTotal(): float
    {
        return round((float) $this->creditApplications()->sum('amount'), 2);
    }

    /** Credit still claimable — applications + refund + write-off
     *  all reduce what the supplier still owes. */
    public function creditOpen(): float
    {
        $closed = $this->appliedTotal()
            + (float) $this->refund_amount
            + (float) $this->writeoff_amount;

        return max(0.0, round((float) $this->credit_total - $closed, 2));
    }

    public function creditStatus(): string
    {
        if ($this->status !== 'dispatched') {
            return 'none';
        }
        $open = $this->creditOpen();

        return $open <= 0.004 ? 'settled' : ($open < (float) $this->credit_total ? 'part_settled' : 'open');
    }
}
