<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B13.4 — Compensation inputs for one staff member.
 *  P-2: bank account, tax PIN and statutory numbers are encrypted at
 *  rest via the `encrypted` cast (APP_KEY lives outside the DB).
 *  P-5/P-6: those fields are $hidden from every serialisation — pages
 *  receive only the server-side masked forms (`masked*()`), and the
 *  full value is read explicitly where a permitted flow needs it
 *  (bank export). Visibility of the whole profile is B13.4-gated. */
class StaffSalaryProfile extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public const SALARY_TYPES = ['monthly', 'hourly', 'contract'];

    public const ENCRYPTED = ['bank_account_no', 'tax_pin', 'nssf_no', 'nhif_no'];

    protected $guarded = ['id', 'company_id'];

    protected $hidden = ['bank_account_no', 'tax_pin', 'nssf_no', 'nhif_no'];

    protected function casts(): array
    {
        return [
            'base_salary' => 'decimal:2',
            'hourly_rate' => 'decimal:2',
            'bank_account_no' => 'encrypted',
            'tax_pin' => 'encrypted',
            'nssf_no' => 'encrypted',
            'nhif_no' => 'encrypted',
            'fixed_allowances' => 'array',
            'fixed_deductions' => 'array',
            'effective_from' => 'date:Y-m-d',
            'active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (StaffSalaryProfile $m) => $m->created_by ??= Auth::id());
        static::updating(fn (StaffSalaryProfile $m) => $m->updated_by = Auth::id());
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    public function fixedAllowancesTotal(): float
    {
        return round(collect($this->fixed_allowances ?? [])->sum(fn ($a) => (float) ($a['amount'] ?? 0)), 2);
    }

    public function fixedDeductionsTotal(): float
    {
        return round(collect($this->fixed_deductions ?? [])->sum(fn ($d) => (float) ($d['amount'] ?? 0)), 2);
    }

    /** Server-side mask (P-5): keep the last 4 characters only. */
    public static function mask(?string $value): ?string
    {
        if (blank($value)) {
            return null;
        }
        $len = mb_strlen($value);

        return $len <= 4 ? str_repeat('•', $len) : str_repeat('•', $len - 4).mb_substr($value, -4);
    }

    public function maskedBankAccount(): ?string
    {
        return self::mask($this->bank_account_no);
    }

    public function maskedTaxPin(): ?string
    {
        return self::mask($this->tax_pin);
    }

    public function maskedNssfNo(): ?string
    {
        return self::mask($this->nssf_no);
    }

    public function maskedNhifNo(): ?string
    {
        return self::mask($this->nhif_no);
    }
}
