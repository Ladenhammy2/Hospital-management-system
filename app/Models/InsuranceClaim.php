<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B9.4 — the prepared claim shell: one claim per sponsor-billed
 *  invoice, `draft → submitted`. B11 builds the rest of the lifecycle
 *  (pre-auth, tracking, remittance, resubmission) on top of this row. */
class InsuranceClaim extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['draft', 'submitted'];

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected $casts = [
        'amount' => 'decimal:2',
        'submitted_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(fn (InsuranceClaim $m) => $m->created_by ??= Auth::id());
        static::updating(fn (InsuranceClaim $m) => $m->updated_by = Auth::id());
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function patientSponsor(): BelongsTo
    {
        return $this->belongsTo(PatientSponsor::class);
    }

    public function sponsor(): BelongsTo
    {
        return $this->belongsTo(Sponsor::class);
    }

    public function preparedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }
}
