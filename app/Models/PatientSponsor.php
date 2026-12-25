<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B1.8 — patient ↔ sponsor coverage link. "Current" means inside the
 *  validity window with an active sponsor — that is what satisfies a
 *  category's requires_sponsor in B1.9 and feeds billing's payer pick. */
class PatientSponsor extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected $casts = [
        'valid_from' => 'date',
        'valid_to' => 'date',
        'is_primary' => 'boolean',
        'coverage_limit' => 'decimal:2',
        'copay_pct' => 'decimal:2',
        'covers_categories' => 'array',
    ];

    protected static function booted(): void
    {
        static::creating(fn (PatientSponsor $m) => $m->created_by ??= Auth::id());
        static::updating(fn (PatientSponsor $m) => $m->updated_by = Auth::id());
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function sponsor(): BelongsTo
    {
        return $this->belongsTo(Sponsor::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Coverage in force right now: inside the validity window (open
     *  ends allowed) and the sponsor itself is active. */
    public function scopeCurrent(Builder $query): Builder
    {
        return $query
            ->where(fn (Builder $q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', now()->toDateString()))
            ->where(fn (Builder $q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', now()->toDateString()))
            ->whereHas('sponsor', fn (Builder $s) => $s->where('active', true));
    }

    public function isCurrent(): bool
    {
        $fromOk = ! $this->valid_from || $this->valid_from->lte(now());
        $toOk = ! $this->valid_to || $this->valid_to->gte(now());

        return $fromOk && $toOk && (bool) $this->sponsor?->active;
    }

    /** A9.20 — the co-pay the member pays: link override wins, then the
     *  sponsor's plan default; null = the plan pays everything. */
    public function copayPct(): ?float
    {
        return $this->copay_pct !== null ? (float) $this->copay_pct
            : ($this->sponsor?->copay_pct !== null ? (float) $this->sponsor->copay_pct : null);
    }

    /** A9.20 — does this coverage pay for the given service category
     *  (A9.2)? NULL covers_categories = everything covered. */
    public function coversCategory(int $serviceCategoryId): bool
    {
        return $this->covers_categories === null
            || in_array($serviceCategoryId, $this->covers_categories, true);
    }
}
