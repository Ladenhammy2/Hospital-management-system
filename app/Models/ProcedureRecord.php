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

/** B4.8 — one operative document for one procedure line, versioned
 *  (C-5). `doc_type`: `op_note` is the operative record proper;
 *  `anaesthesia` is the anaesthetist's chart — a separate signature
 *  path when the line ran under regional/sedation/general.
 *  Lifecycle: draft (the author's working copy) → final (submitted
 *  for approval) → amended (superseded, never edited in place).
 *  `approved_at` is the visibility gate — nothing is chart-visible
 *  or printable until approved (C-6 analogue), and reported ≠
 *  approved is enforced by the service (Z-4 SoD). */
#[Fillable(['procedure_order_item_id', 'doc_type', 'version', 'amends_id', 'amendment_reason', 'status', 'technique', 'findings', 'outcome', 'complications', 'reported_by', 'reported_at', 'approved_by', 'approved_at', 'rejected_reason', 'notes'])]
class ProcedureRecord extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['draft', 'final', 'amended'];

    public const DOC_TYPES = ['op_note', 'anaesthesia'];

    /** Deep anaesthesia — lines under these classes need BOTH
     *  documents approved before the item reaches `approved`. */
    public const DEEP_ANESTHESIA = ['regional', 'sedation', 'general'];

    protected function casts(): array
    {
        return [
            'reported_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (ProcedureRecord $m) => $m->created_by ??= Auth::id());
        static::updating(fn (ProcedureRecord $m) => $m->updated_by = Auth::id());
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(ProcedureOrderItem::class, 'procedure_order_item_id');
    }

    /** The record this version corrects (C-5 chain backwards). */
    public function amends(): BelongsTo
    {
        return $this->belongsTo(ProcedureRecord::class, 'amends_id');
    }

    public function reportedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function isFinal(): bool
    {
        return $this->status === 'final';
    }

    /** Approved = the C-6 analogue — chart-visible and printable. */
    public function isApproved(): bool
    {
        return $this->approved_at !== null;
    }

    public function isAnaesthesia(): bool
    {
        return $this->doc_type === 'anaesthesia';
    }
}
