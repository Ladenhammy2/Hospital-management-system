<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B9.6 — discount / waiver request. F-4: permission + mandatory reason
 *  + a different user's approval before money moves (Z-4/Z-5). An
 *  approved discount posts a NEGATIVE invoice item — the ledger stays
 *  the truth, the bill is never edited down (F-1). */
class InvoiceDiscount extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const KINDS = ['discount', 'waiver'];
    public const MODES = ['percent', 'amount'];
    public const STATUSES = ['pending', 'approved', 'rejected', 'reversed'];

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected $casts = [
        'value' => 'decimal:2',
        'amount' => 'decimal:2',
        'decided_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(fn (InvoiceDiscount $m) => $m->created_by ??= Auth::id());
        static::updating(fn (InvoiceDiscount $m) => $m->updated_by = Auth::id());
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function invoiceItem(): BelongsTo
    {
        return $this->belongsTo(InvoiceItem::class);
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isApproved(): bool
    {
        return $this->status === 'approved';
    }

    public function label(): string
    {
        return $this->mode === 'percent'
            ? "{$this->kind} {$this->value}%"
            : "{$this->kind} {$this->amount}";
    }
}
