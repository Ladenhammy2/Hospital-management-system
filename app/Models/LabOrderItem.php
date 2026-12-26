<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B5.7 — one test line on a requisition. Status is the lab pipeline:
 *  ordered → collected → received → resulted → verified | cancelled.
 *  The doctor's slice writes `ordered`/`cancelled`; B6 owns the rest —
 *  a line past `ordered` can only be withdrawn by the lab. */
#[Fillable(['lab_order_id', 'lab_test_id', 'panel_test_id', 'status', 'diagnosis_id', 'consent_obtained', 'consent_note', 'cancelled_by', 'cancelled_at', 'cancelled_reason'])]
class LabOrderItem extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['ordered', 'collected', 'received', 'resulted', 'verified', 'cancelled'];

    protected function casts(): array
    {
        return [
            'cancelled_at' => 'datetime',
            'consent_obtained' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (LabOrderItem $m) => $m->created_by ??= Auth::id());
        static::updating(fn (LabOrderItem $m) => $m->updated_by = Auth::id());
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(LabOrder::class, 'lab_order_id');
    }

    public function test(): BelongsTo
    {
        return $this->belongsTo(LabTest::class, 'lab_test_id');
    }

    /** A6.3 — the panel that expanded this line (null = picked
     *  directly). Drives bundle pricing in billLabOrder. */
    public function panel(): BelongsTo
    {
        return $this->belongsTo(LabTest::class, 'panel_test_id');
    }

    public function diagnosis(): BelongsTo
    {
        return $this->belongsTo(Diagnosis::class);
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** Every draw this line rode — the latest sample is the live one
     *  (an earlier rejected attempt stays on the pivot for history). */
    public function samples(): BelongsToMany
    {
        return $this->belongsToMany(LabSample::class, 'lab_sample_items')
            ->withTimestamps();
    }

    public function latestSample(): ?LabSample
    {
        return $this->samples()->latest('lab_samples.created_at')->first();
    }

    /** The result version chain for this line (v1, v2, … — C-5). */
    public function results(): HasMany
    {
        return $this->hasMany(LabResult::class, 'lab_order_item_id');
    }

    /** B6.11 — send-outs tracked over this line. */
    public function referrals(): HasMany
    {
        return $this->hasMany(LabReferral::class, 'lab_order_item_id');
    }

    /** The live result — highest version, whatever its state. */
    public function latestResult(): ?LabResult
    {
        return $this->results()->orderByDesc('version')->first();
    }

    /** C-6 — the version the clinician is allowed to see: the newest
     *  one that has been released (an earlier released version still
     *  shows while its replacement is being verified). */
    public function releasedResult(): ?LabResult
    {
        return $this->results()
            ->whereNotNull('released_at')
            ->orderByDesc('version')
            ->first();
    }

    public function isOrdered(): bool
    {
        return $this->status === 'ordered';
    }
}
