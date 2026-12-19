<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** B9.11 — deposit / advance money held against a patient (not an
 *  invoice). F-6 binds the collection to the collector's open shift;
 *  `remaining()` derives from the application legs (F-10 — never
 *  typed). Applying mints a `payments` row (method 'deposit') so the
 *  receipt vocabulary is preserved end to end. */
class PatientDeposit extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['posted', 'exhausted', 'reversed'];

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected $casts = [
        'amount' => 'decimal:2',
        'received_at' => 'datetime',
        'reversed_at' => 'datetime',
    ];

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(CashierShift::class, 'cashier_shift_id');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function reverser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }

    public function applications(): HasMany
    {
        return $this->hasMany(DepositApplication::class, 'deposit_id');
    }

    /** Unapplied balance — F-10 derived, never a column. */
    public function remaining(): float
    {
        return round((float) $this->amount - (float) $this->applications()->sum('amount'), 2);
    }

    public function isOpen(): bool
    {
        return $this->status === 'posted';
    }
}
