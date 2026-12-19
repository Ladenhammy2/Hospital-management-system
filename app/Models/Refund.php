<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B9.7 — money OUT to the patient: the pay-out leg for a credit
 *  balance (returns leave paid_total > total). Immutable once posted
 *  (F-1): mistakes reverse with a mandatory reason and a second user
 *  (Z-4), never update/delete. Methods/reference rules mirror
 *  Payment — a refund goes out the same rails money came in. */
class Refund extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['posted', 'reversed'];

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected $casts = [
        'amount' => 'decimal:2',
        'refunded_at' => 'datetime',
        'reversed_at' => 'datetime',
        'printed_count' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (Refund $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Refund $m) => $m->updated_by = Auth::id());
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(CashierShift::class, 'cashier_shift_id');
    }

    public function refundedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'refunded_by');
    }

    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }
}
