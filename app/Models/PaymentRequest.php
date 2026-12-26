<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** V-13 outbound — an outbound payment request (mobile-money/link)
 *  awaiting the provider's callback. `provider_ref` is OUR reference
 *  echoed back — the idempotency key (unique per company); a settled
 *  request points at the `payments` row via client_ref. */
class PaymentRequest extends Model
{
    use BelongsToBranch, BelongsToCompany;

    public const STATUSES = ['initiated', 'paid', 'failed', 'expired'];

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected $casts = [
        'amount' => 'decimal:2',
        'response' => 'array',
        'initiated_at' => 'datetime',
        'paid_at' => 'datetime',
        'failed_at' => 'datetime',
    ];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function initiatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by');
    }

    public function isOpen(): bool
    {
        return $this->status === 'initiated';
    }
}
