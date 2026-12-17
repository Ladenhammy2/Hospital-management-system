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

/** B5.7 — one test line on a requisition. Status is the lab pipeline:
 *  ordered → collected → received → resulted → verified | cancelled.
 *  The doctor's slice writes `ordered`/`cancelled`; B6 owns the rest —
 *  a line past `ordered` can only be withdrawn by the lab. */
#[Fillable(['lab_order_id', 'lab_test_id', 'status', 'diagnosis_id', 'cancelled_by', 'cancelled_at', 'cancelled_reason'])]
class LabOrderItem extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['ordered', 'collected', 'received', 'resulted', 'verified', 'cancelled'];

    protected function casts(): array
    {
        return [
            'cancelled_at' => 'datetime',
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
