<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B5.7 — the lab requisition on an encounter (D-2). Status rolls up
 *  from the per-test lab machine the items carry (D-9): ordered →
 *  in_progress → completed, or cancelled. `syncFromItems()` recomputes
 *  it inside the same transaction that moved an item, audited like any
 *  other write. C-9: ordering clinician stamped; F-3: charges reverse
 *  only via cancel. */
#[Fillable(['encounter_id', 'ordered_by', 'ordered_at', 'status', 'priority', 'clinical_note', 'cancelled_by', 'cancelled_at', 'cancelled_reason'])]
class LabOrder extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const PRIORITIES = ['routine', 'urgent', 'stat'];

    protected function casts(): array
    {
        return [
            'ordered_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (LabOrder $m) => $m->created_by ??= Auth::id());
        static::updating(fn (LabOrder $m) => $m->updated_by = Auth::id());
    }

    public function encounter(): BelongsTo
    {
        return $this->belongsTo(Encounter::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(LabOrderItem::class);
    }

    public function orderedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ordered_by');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function isOrdered(): bool
    {
        return $this->status === 'ordered';
    }

    /** Still open for lab work — draws and results keep landing. */
    public function isOpen(): bool
    {
        return in_array($this->status, ['ordered', 'in_progress'], true);
    }

    /** Every line still pre-collection — the whole order can withdraw. */
    public function allItemsPending(): bool
    {
        return $this->items()->whereNotIn('status', ['ordered', 'cancelled'])->doesntExist();
    }

    /** Roll the order status up from its items (D-9's enforced list):
     *  every line cancelled → cancelled; every live line verified →
     *  completed; any line past `ordered` → in_progress. Audited like a
     *  write — call inside the transaction that changed the item. */
    public function syncFromItems(User $actor, string $pageKey): void
    {
        // Always the last lock taken — items/results are locked before
        // the order everywhere, so no deadlock cycle (V-9).
        $fresh = static::whereKey($this->id)->lockForUpdate()->firstOrFail();
        if ($fresh->status === 'cancelled') {
            return;
        }

        $statuses = $fresh->items()->pluck('status');
        $live = $statuses->reject(fn ($s) => $s === 'cancelled')->values();

        $new = 'ordered';
        if ($statuses->isNotEmpty() && $live->isEmpty()) {
            $new = 'cancelled';
        } elseif ($live->isNotEmpty() && $live->every(fn ($s) => $s === 'verified')) {
            $new = 'completed';
        } elseif ($live->contains(fn ($s) => $s !== 'ordered')) {
            $new = 'in_progress';
        }

        if ($new === $fresh->status) {
            return;
        }

        $old = $fresh->status;
        $fields = ['status' => $new];
        if ($new === 'cancelled') {
            $fields += ['cancelled_by' => $actor->id, 'cancelled_at' => now(),
                'cancelled_reason' => 'All test lines withdrawn'];
        }
        $fresh->update($fields);
        $this->status = $new;

        AuditLogger::record('update', $fresh,
            old: ['status' => $old], new: $fields,
            module: 'laboratory', pageKey: $pageKey,
            reason: "Order status → {$new}");
    }
}
