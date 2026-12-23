<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B11.1 — insurer pre-authorization, anchored to the coverage link
 *  (patient_sponsors) like the claims it unlocks. `PAU-*`,
 *  draft → submitted → approved | rejected; expiry/exhaustion are
 *  DERIVED (valid_to passed, or approved amount consumed by linked
 *  claims) — never typed. Only enforced when the sponsor arms
 *  `requires_preauth`. */
class InsurancePreauth extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['draft', 'submitted', 'approved', 'rejected', 'expired', 'exhausted'];

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected $casts = [
        'amount_requested' => 'decimal:2',
        'amount_approved' => 'decimal:2',
        'valid_from' => 'date',
        'valid_to' => 'date',
        'submitted_at' => 'datetime',
        'decided_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(fn (InsurancePreauth $m) => $m->created_by ??= Auth::id());
        static::updating(fn (InsurancePreauth $m) => $m->updated_by = Auth::id());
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

    /** The claims this pre-authorization covers (B11.2 submits). */
    public function claims(): HasMany
    {
        return $this->hasMany(InsuranceClaim::class, 'preauth_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    /** Approved, inside its validity window, with headroom left —
     *  the three conditions a claim's pre-auth gate checks (D4). */
    public function isUsable(): bool
    {
        return $this->status === 'approved'
            && ! $this->isExpired()
            && $this->remainingApproved() > 0;
    }

    public function isExpired(): bool
    {
        return $this->status === 'approved'
            && $this->valid_to !== null
            && $this->valid_to->lt(now()->startOfDay());
    }

    /** Headroom left on the approved amount — live claims (not
     *  cancelled/rejected) consume it (F-10 derivation). A claim may
     *  be excluded when checking whether THIS pre-auth covers that
     *  same claim — otherwise a stamped reservation double-counts. */
    public function remainingApproved(?int $excludeClaimId = null): float
    {
        if ($this->amount_approved === null) {
            return 0.0;
        }

        $consumed = (float) $this->claims()
            ->whereNotIn('status', ['cancelled', 'rejected'])
            ->when($excludeClaimId, fn ($q) => $q->where('id', '!=', $excludeClaimId))
            ->sum('amount');

        return round((float) $this->amount_approved - $consumed, 2);
    }

    /** Covering approved pre-auths for a coverage link, most room first. */
    public function scopeUsableFor(Builder $q, int $patientSponsorId): Builder
    {
        return $q->where('patient_sponsor_id', $patientSponsorId)
            ->where('status', 'approved')
            ->where(fn (Builder $w) => $w
                ->whereNull('valid_from')->orWhere('valid_from', '<=', now()->toDateString()))
            ->where(fn (Builder $w) => $w
                ->whereNull('valid_to')->orWhere('valid_to', '>=', now()->toDateString()))
            ->orderByDesc('amount_approved');
    }
}
