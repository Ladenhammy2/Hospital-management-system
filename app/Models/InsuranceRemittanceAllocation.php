<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** B11.4 — one settlement leg: remittance → invoice. The leg IS the
 *  truth — invoice `paid_total` and claim `amount_paid` both derive
 *  from these rows (F-10); reversing a remittance unwinds them.
 *  Same shape as `deposit_applications` (B9.11). */
class InsuranceRemittanceAllocation extends Model
{
    use BelongsToBranch, BelongsToCompany;

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected $casts = [
        'amount' => 'decimal:2',
        'applied_at' => 'datetime',
    ];

    public function remittance(): BelongsTo
    {
        return $this->belongsTo(InsuranceRemittance::class, 'insurance_remittance_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function appliedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'applied_by');
    }
}
