<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B5.11 — an issued medical certificate / sick note on the
 *  encounter (D-2). Written once (status `issued`); the only move
 *  after that is cancellation — paperwork is never edited after
 *  issue (D-7/D-9). `created_by` is the issuing clinician (C-9). */
#[Fillable([
    'cert_number', 'cert_type', 'title', 'body',
    'valid_from', 'valid_to', 'certificate_template_id',
    'diagnosis_snapshot', 'status', 'patient_id', 'visit_id',
    'encounter_id', 'cancelled_by', 'cancellation_reason',
])]
class MedicalCertificate extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const TYPES = CertificateTemplate::TYPES;
    public const STATUSES = ['issued', 'cancelled'];

    protected function casts(): array
    {
        return [
            'valid_from' => 'date',
            'valid_to' => 'date',
            'diagnosis_snapshot' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (MedicalCertificate $m) => $m->created_by ??= Auth::id());
        static::updating(fn (MedicalCertificate $m) => $m->updated_by = Auth::id());
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
    }

    public function encounter(): BelongsTo
    {
        return $this->belongsTo(Encounter::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(CertificateTemplate::class, 'certificate_template_id');
    }

    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function isIssued(): bool
    {
        return $this->status === 'issued';
    }

    public function typeLabel(): string
    {
        return str($this->cert_type)->replace('_', ' ')->title();
    }

    /** Human rest-period line for the card, e.g. "17 Dec – 20 Dec 2026". */
    public function validityLabel(): ?string
    {
        if (! $this->valid_from && ! $this->valid_to) {
            return null;
        }

        return trim(($this->valid_from?->format('j M') ?? '…')
            .' – '.($this->valid_to?->format('j M Y') ?? '…'));
    }
}
