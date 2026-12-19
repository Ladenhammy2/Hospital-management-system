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

/** B9.8 — a cashier's till session (F-6). open → closed → approved.
 *  Every payment/refund posts against the cashier's open shift;
 *  closing snapshots declared vs derived-expected cash and needs a
 *  variance reason; a supervisor approves (Z-4 ≠ cashier).
 *  Closed/approved shifts are read-only. */
class CashierShift extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['open', 'closed', 'approved'];

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected $casts = [
        'opening_float' => 'decimal:2',
        'declared_cash' => 'decimal:2',
        'expected_cash' => 'decimal:2',
        'variance' => 'decimal:2',
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
        'approved_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(fn (CashierShift $m) => $m->created_by ??= Auth::id());
        static::updating(fn (CashierShift $m) => $m->updated_by = Auth::id());
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    /** Cash the drawer should hold right now: float + posted cash
     *  receipts − posted cash refunds (reversed legs excluded by
     *  status — they never reach the drawer). */
    public function expectedCash(): float
    {
        $in = (float) $this->payments()->where('method', 'cash')
            ->where('status', 'posted')->sum('amount');
        $out = (float) $this->refunds()->where('method', 'cash')
            ->where('status', 'posted')->sum('amount');

        return (float) $this->opening_float + $in - $out;
    }
}
