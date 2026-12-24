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
use LogicException;

/** B13.4 — Monthly payroll run (PAY-* number, F-9).
 *  draft → calculated → approved → paid; draft/calculated → cancelled.
 *  F-1 seal (defence in depth, the service is the primary gate): once
 *  approved, money figures are frozen — only the payment-stage columns
 *  may still change, and a sealed run can never be deleted. */
class PayrollRun extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['draft', 'calculated', 'approved', 'paid', 'cancelled'];

    public const SEALED = ['approved', 'paid'];

    /** Columns a sealed run may still change (approval → payment step). */
    public const SEALED_MUTABLE = [
        'status', 'paid_by', 'paid_at', 'bank_account_id',
        'payment_journal_entry_id', 'updated_by', 'updated_at',
    ];

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected function casts(): array
    {
        $money = collect([
            'total_basic', 'total_allowances', 'total_overtime', 'total_gross',
            'total_paye', 'total_nssf', 'total_nhif', 'total_housing_levy',
            'total_other_deductions', 'total_deductions', 'total_net',
        ])->mapWithKeys(fn ($c) => [$c => 'decimal:2'])->all();

        return $money + [
            'staff_count' => 'integer',
            'calculated_at' => 'datetime',
            'approved_at' => 'datetime',
            'paid_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (PayrollRun $m) => $m->created_by ??= Auth::id());

        static::updating(function (PayrollRun $m) {
            $m->updated_by = Auth::id();
            if (in_array($m->getOriginal('status'), self::SEALED, true)) {
                $illegal = array_diff(array_keys($m->getDirty()), self::SEALED_MUTABLE);
                if ($illegal) {
                    throw new LogicException('Payroll run is sealed (F-1): cannot change '.implode(', ', $illegal).'.');
                }
            }
        });

        static::deleting(function (PayrollRun $m) {
            if (in_array($m->status, self::SEALED, true)) {
                throw new LogicException('A sealed payroll run cannot be deleted (F-1).');
            }
        });
    }

    public function payslips(): HasMany
    {
        return $this->hasMany(Payslip::class);
    }

    public function fiscalPeriod(): BelongsTo
    {
        return $this->belongsTo(FiscalPeriod::class);
    }

    public function preparedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function paidBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function paymentJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'payment_journal_entry_id');
    }

    public function isSealed(): bool
    {
        return in_array($this->status, self::SEALED, true);
    }

    public function isEditable(): bool
    {
        return in_array($this->status, ['draft', 'calculated'], true);
    }
}
