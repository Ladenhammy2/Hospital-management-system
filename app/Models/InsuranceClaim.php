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

/** B9.4 + B11 — the claim paper: one claim covers the patient's whole
 *  sponsor-billed set (B9.12 — `invoices.insurance_claim_id`).
 *  Lifecycle: draft → submitted → queried → resubmitted →
 *  part_paid → paid | rejected | cancelled. Same paper survives a
 *  rejection — `attempt` counts resubmissions, `claim_number` is
 *  stable (V-8). Settlement derives from remittance allocation legs
 *  (F-10); `insurance_claim_events` is the append-only trail (B11.3). */
class InsuranceClaim extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = [
        'draft', 'submitted', 'queried', 'resubmitted',
        'part_paid', 'paid', 'rejected', 'cancelled',
    ];

    /** Statuses a remittance may still post against (B11.4). */
    public const REMITTABLE = ['submitted', 'queried', 'resubmitted', 'part_paid'];

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected $casts = [
        'amount' => 'decimal:2',
        'attempt' => 'integer',
        'exceeds_limit' => 'boolean',
        'submitted_at' => 'datetime',
        'last_event_at' => 'datetime',
        'queried_at' => 'datetime',
        'rejected_at' => 'datetime',
        'resubmitted_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(fn (InsuranceClaim $m) => $m->created_by ??= Auth::id());
        static::updating(fn (InsuranceClaim $m) => $m->updated_by = Auth::id());
    }

    /** The bills this claim covers (B9.12 — a patient's sponsor set). */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'insurance_claim_id');
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function patientSponsor(): BelongsTo
    {
        return $this->belongsTo(PatientSponsor::class);
    }

    public function sponsor(): BelongsTo
    {
        return $this->belongsTo(Sponsor::class);
    }

    /** The covering pre-authorization (B11.1 — set when the sponsor
     *  arms `requires_preauth`, advisory otherwise). */
    public function preauth(): BelongsTo
    {
        return $this->belongsTo(InsurancePreauth::class, 'preauth_id');
    }

    /** Append-only tracking feed (B11.3). */
    public function events(): HasMany
    {
        return $this->hasMany(InsuranceClaimEvent::class)->orderBy('id');
    }

    public function remittances(): HasMany
    {
        return $this->hasMany(InsuranceRemittance::class);
    }

    /** The settlement legs across all remittances on this paper —
     *  allocations point at invoices; invoices ride the claim. */
    public function allocations(): \Illuminate\Database\Eloquent\Relations\HasManyThrough
    {
        return $this->hasManyThrough(
            InsuranceRemittanceAllocation::class, Invoice::class,
            'insurance_claim_id', 'invoice_id', 'id', 'id');
    }

    public function preparedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    /** The paper is still alive at the insurer — money may still land. */
    public function isOpen(): bool
    {
        return in_array($this->status, static::REMITTABLE, true);
    }

    /** What the insurer has actually paid — derived from posted
     *  allocation legs (F-10; reversed remittances contribute nothing). */
    public function amountPaid(): float
    {
        return round((float) $this->remittances()
            ->where('status', 'posted')
            ->join('insurance_remittance_allocations',
                'insurance_remittance_allocations.insurance_remittance_id',
                '=', 'insurance_remittances.id')
            ->sum('insurance_remittance_allocations.amount'), 2);
    }

    /** Live (non-cancelled) billed total — what the paper is worth now. */
    public function liveTotal(): float
    {
        return round((float) $this->invoices()
            ->where('status', '!=', 'cancelled')->sum('total'), 2);
    }
}
