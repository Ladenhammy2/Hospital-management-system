<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B5.15 — one recorded vaccine dose on a patient. Append-only
 *  clinical data: corrections are void + re-record, never edits
 *  (D-7). `catch_up` marks doses beyond the catalogue schedule;
 *  `next_due_at` is the follow-up snapshot taken at record time. */
class Vaccination extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id', 'branch_id'];

    public const STATUSES = ['posted', 'voided'];

    protected $casts = [
        'administered_at' => 'datetime',
        'next_due_at' => 'datetime',
        'voided_at' => 'datetime',
        'catch_up' => 'boolean',
        'dose_no' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (Vaccination $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Vaccination $m) => $m->updated_by = Auth::id());
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function vaccine(): BelongsTo
    {
        return $this->belongsTo(Vaccine::class);
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
    }

    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isPosted(): bool
    {
        return $this->status === 'posted';
    }
}
