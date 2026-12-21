<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B5.6 — the prescription document on an encounter. draft → signed
 *  (C-9 stamps the prescriber; C-2 checks run at sign) → dispensed
 *  by B8 | cancelled. A signed Rx is what the pharmacy worklist reads
 *  — never deleted (D-7). */
#[Fillable(['encounter_id', 'prescriber_id', 'status', 'signed_by', 'signed_at', 'cancelled_by', 'cancelled_at', 'cancelled_reason'])]
class Prescription extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['draft', 'signed', 'part_dispensed', 'dispensed', 'cancelled'];

    protected function casts(): array
    {
        return [
            'signed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (Prescription $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Prescription $m) => $m->updated_by = Auth::id());
    }

    public function encounter(): BelongsTo
    {
        return $this->belongsTo(Encounter::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PrescriptionItem::class);
    }

    public function prescriber(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prescriber_id');
    }

    /** The meds bill raised at signing (B8.2↔B9 pay-before-dispense). */
    public function invoice(): HasMany
    {
        return $this->hasMany(Invoice::class, 'source_id')
            ->where('source_type', 'prescription');
    }

    public function signedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_by');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function isSigned(): bool
    {
        return $this->status === 'signed';
    }
}
