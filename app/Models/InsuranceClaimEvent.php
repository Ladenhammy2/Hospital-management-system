<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** B11.3 — the claim tracking feed. Append-only ledger: every lifecycle
 *  transition and every remittance leg writes one row through
 *  ClaimService::postClaimEvent — no update or delete path exists by
 *  design (audit-grade trail, mirrors the movement-ledger shape). */
class InsuranceClaimEvent extends Model
{
    use BelongsToBranch, BelongsToCompany;

    public const EVENTS = [
        'prepared', 'submitted', 'queried', 'answered',
        'resubmitted', 'rejected', 'remitted', 'reversed',
        'part_paid', 'paid', 'cancelled',
    ];

    protected $guarded = ['id', 'company_id', 'branch_id'];

    public function claim(): BelongsTo
    {
        return $this->belongsTo(InsuranceClaim::class, 'insurance_claim_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
