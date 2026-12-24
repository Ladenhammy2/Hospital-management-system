<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/** B9.3 seed — a posted payment against an invoice. Exists already so
 *  pay-first dispensing can gate on invoice.status='paid'. Reversal is
 *  a status change with a mandatory reason, never a delete (D-7/U-2). */
#[Fillable(['invoice_id', 'cashier_shift_id', 'bank_account_id', 'receipt_number', 'amount', 'method', 'reference', 'client_ref', 'printed_count', 'status', 'reversed_reason', 'received_by', 'received_at'])]
class Payment extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory;

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public const STATUSES = ['posted', 'reversed'];
    public const METHODS = ['cash', 'mobile', 'card', 'bank'];
    /** Till-side collect methods — 'deposit' is only ever written by a
     *  deposit application (B9.11), never offered on the collect card. */
    public const ALL_METHODS = ['cash', 'mobile', 'card', 'bank', 'deposit'];

    /** Methods that must carry an external transaction reference. */
    public const REFERENCE_REQUIRED = ['mobile', 'card', 'bank'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'received_at' => 'datetime',
            'printed_count' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (Payment $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Payment $m) => $m->updated_by = Auth::id());
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(CashierShift::class, 'cashier_shift_id');
    }

    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }
}
