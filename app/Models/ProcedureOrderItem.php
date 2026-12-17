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

/** B5.9 — one procedure on a requisition. `site` is the anatomical
 *  spot ("left forearm"); `anesthesia` is the class the doctor
 *  requests — the anaesthetist's plan is the procedure room's call.
 *  Status pipeline is the room's: ordered → scheduled → in_progress →
 *  done | cancelled; the doctor writes ordered/cancelled only. */
#[Fillable(['procedure_order_id', 'procedure_id', 'site', 'anesthesia', 'status', 'diagnosis_id', 'cancelled_by', 'cancelled_at', 'cancelled_reason'])]
class ProcedureOrderItem extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['ordered', 'scheduled', 'in_progress', 'done', 'cancelled'];

    public const ANESTHESIA = ['none', 'local', 'regional', 'sedation', 'general'];

    protected function casts(): array
    {
        return [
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

    public function isOrdered(): bool
    {
        return $this->status === 'ordered';
    }
}
