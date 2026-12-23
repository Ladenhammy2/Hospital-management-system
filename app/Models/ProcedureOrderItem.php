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

/** B5.9 — one procedure on a requisition. `site` is the anatomical
 *  spot ("left forearm"); `anesthesia` is the class the doctor
 *  requests — the anaesthetist's plan is the procedure room's call.
 *  Status pipeline is the room's (B4.6): ordered → scheduled →
 *  in_progress → done | cancelled; the doctor writes ordered/cancelled
 *  only. The slot set (room/scheduled_for/starter/performer) and the
 *  consent record ride the line like imaging_order_items'. */
#[Fillable(['procedure_order_id', 'procedure_id', 'site', 'anesthesia', 'status', 'diagnosis_id',
    'room_id', 'scheduled_for', 'scheduled_by', 'started_by', 'started_at',
    'performed_by', 'performed_at', 'perform_note',
    'consent_obtained', 'consent_note', 'consent_by', 'consent_at',
    'cancelled_by', 'cancelled_at', 'cancelled_reason'])]
class ProcedureOrderItem extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    /** B4.8 — `done` = clinically performed; `documented` = a record
     *  submitted for sign-off; `approved` = all required documents
     *  signed (documents-complete gate). Items never given a record
     *  stay `done` — the perform_note fallback. */
    public const STATUSES = ['ordered', 'scheduled', 'in_progress', 'done', 'documented', 'approved', 'cancelled'];

    /** The done-set — clinically complete (the parent order's
     *  `completed` rollup counts all three). */
    public const DONE_SET = ['done', 'documented', 'approved'];

    public const ANESTHESIA = ['none', 'local', 'regional', 'sedation', 'general'];

    protected function casts(): array
    {
        return [
            'scheduled_for' => 'datetime',
            'started_at' => 'datetime',
            'performed_at' => 'datetime',
            'consent_obtained' => 'boolean',
            'consent_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (ProcedureOrderItem $m) => $m->created_by ??= Auth::id());
        static::updating(fn (ProcedureOrderItem $m) => $m->updated_by = Auth::id());
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(ProcedureOrder::class, 'procedure_order_id');
    }

    public function procedure(): BelongsTo
    {
        return $this->belongsTo(Procedure::class, 'procedure_id');
    }

    public function diagnosis(): BelongsTo
    {
        return $this->belongsTo(Diagnosis::class);
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class, 'room_id');
    }

    public function scheduledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'scheduled_by');
    }

    public function startedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    public function performedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by');
    }

    public function consentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'consent_by');
    }

    /** B4.11 — scanned consent forms attached to this line. */
    public function consentDocuments(): HasMany
    {
        return $this->hasMany(ProcedureConsentDocument::class, 'procedure_order_item_id');
    }

    /** B4.8 — the versioned documents on this line. */
    public function records(): HasMany
    {
        return $this->hasMany(ProcedureRecord::class);
    }

    /** B4.10 — the usage receipt: consumables this line drew. */
    public function usages(): HasMany
    {
        return $this->hasMany(ProcedureOrderItemUsage::class);
    }

    /** Latest version of one document kind, if any. */
    public function currentRecord(string $docType = 'op_note'): ?ProcedureRecord
    {
        return $this->records()->where('doc_type', $docType)
            ->orderByDesc('version')->first();
    }

    /** Document kinds this line must have APPROVED to reach the
     *  item's `approved` status — op note always; the anaesthesia
     *  chart joins when the line ran under deep anaesthesia. */
    public function requiredDocTypes(): array
    {
        $docs = ['op_note'];
        if (in_array($this->anesthesia, ProcedureRecord::DEEP_ANESTHESIA, true)) {
            $docs[] = 'anaesthesia';
        }

        return $docs;
    }

    public function isOrdered(): bool
    {
        return $this->status === 'ordered';
    }

    /** Booked slot window for overlap checks — half-open
     *  [scheduled_for, scheduled_for + duration_minutes). */
    public function slotEnd(): ?\Carbon\Carbon
    {
        if (! $this->scheduled_for) {
            return null;
        }

        return $this->scheduled_for->copy()
            ->addMinutes((int) ($this->procedure?->duration_minutes ?? 30) ?: 30);
    }
}
