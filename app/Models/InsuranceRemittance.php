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

/** B11.4 — the sponsor settlement paper (`RMT-*`). Finance-desk money:
 *  the insurer pays the claim by bank/cheque/cash — no cashier shift
 *  binds (D1, supplier_payments precedent). Settlement never types onto
 *  the invoice: `insurance_remittance_allocations` legs stamp
 *  `paid_total` and roll status (D2, F-10). `client_ref` replays
 *  per claim (V-8); reversal is a second-user act (Z-4, no override). */
class InsuranceRemittance extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['posted', 'reversed'];

    // Sponsor money arrives differently from till money — its own
    // vocabulary (bank transfer, cheque), deliberately NOT Payment::METHODS.
    public const METHODS = ['cash', 'bank', 'cheque', 'mobile'];
    public const REFERENCE_REQUIRED = ['bank', 'cheque', 'mobile'];

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected $casts = [
        'amount' => 'decimal:2',
        'received_at' => 'datetime',
        'reversed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(fn (InsuranceRemittance $m) => $m->created_by ??= Auth::id());
        static::updating(fn (InsuranceRemittance $m) => $m->updated_by = Auth::id());
    }

    public function sponsor(): BelongsTo
    {
        return $this->belongsTo(Sponsor::class);
    }

    public function claim(): BelongsTo
    {
        return $this->belongsTo(InsuranceClaim::class, 'insurance_claim_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(InsuranceRemittanceAllocation::class);
    }

    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }

    public function isPosted(): bool
    {
        return $this->status === 'posted';
    }
}
