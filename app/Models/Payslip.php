<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** B13.4 — One staff member's pay for one run (PSLIP-* number, F-9).
 *  Itemized allowances/deductions are snapshots taken at calculation
 *  (D-8). F-1 seal: once approved/paid only the status and the F-9
 *  print counter may change, and the row can never be deleted. */
class Payslip extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory;

    public const STATUSES = ['draft', 'approved', 'paid', 'cancelled'];

    public const SEALED = ['approved', 'paid'];

    public const SEALED_MUTABLE = ['status', 'printed_count', 'updated_at'];

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected function casts(): array
    {
        $money = collect([
            'base_salary', 'allowances_total', 'overtime_pay', 'absence_deduction',
            'gross_pay', 'taxable_pay', 'paye', 'nssf', 'nhif', 'housing_levy',
            'deductions_total', 'net_pay',
        ])->mapWithKeys(fn ($c) => [$c => 'decimal:2'])->all();

        return $money + [
            'allowances' => 'array',
            'deductions' => 'array',
            'overtime_hours' => 'decimal:2',
            'days_worked' => 'decimal:1',
            'days_absent' => 'decimal:1',
            'days_leave' => 'decimal:1',
            'printed_count' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (Payslip $m) {
            if (in_array($m->getOriginal('status'), self::SEALED, true)) {
                $illegal = array_diff(array_keys($m->getDirty()), self::SEALED_MUTABLE);
                if ($illegal) {
                    throw new LogicException('Payslip is sealed (F-1): cannot change '.implode(', ', $illegal).'.');
                }
            }
        });

        static::deleting(function (Payslip $m) {
            if (in_array($m->status, self::SEALED, true)) {
                throw new LogicException('A sealed payslip cannot be deleted (F-1).');
            }
        });
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    public function isSealed(): bool
    {
        return in_array($this->status, self::SEALED, true);
    }

    /** F-9 — any print after the first is a marked COPY. */
    public function isCopy(): bool
    {
        return $this->printed_count > 1;
    }
}
