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

/** B5.8 — the imaging requisition on an encounter (D-2). Doctor-side
 *  status is ordered | cancelled; the radiology pipeline (scheduled →
 *  performed → reported → approved) lives on the items and is owned
 *  by B7. C-9: ordering clinician stamped. */
#[Fillable(['encounter_id', 'ordered_by', 'ordered_at', 'status', 'priority', 'clinical_note', 'buyer_first_name', 'buyer_middle_name', 'buyer_last_name', 'buyer_age', 'buyer_gender_id', 'buyer_name', 'cancelled_by', 'cancelled_at', 'cancelled_reason'])]
class ImagingOrder extends Model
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
        static::creating(fn (ImagingOrder $m) => $m->created_by ??= Auth::id());
        static::updating(fn (ImagingOrder $m) => $m->updated_by = Auth::id());
    }

    public function encounter(): BelongsTo
    {
        return $this->belongsTo(Encounter::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(ImagingOrderItem::class);
    }

    public function orderedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ordered_by');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** B7.6 — the anonymous walk-in's captured gender (buyer_* ride
     *  the order like the counter sale's dispensations.buyer_*). */
    public function buyerGender(): BelongsTo
    {
        return $this->belongsTo(Gender::class, 'buyer_gender_id');
    }

    public function isOrdered(): bool
    {
        return $this->status === 'ordered';
    }

    /** Still open for radiology work — studies keep landing. */
    public function isOpen(): bool
    {
        return in_array($this->status, ['ordered', 'in_progress'], true);
    }

    /** Every line still pre-scheduling — the whole order can withdraw. */
    public function allItemsPending(): bool
    {
        return $this->items()->whereNotIn('status', ['ordered', 'cancelled'])->doesntExist();
    }

    /** Roll the order status up from its items (D-9's enforced list):
     *  every line cancelled → cancelled; every live line approved →
     *  completed; any line past `ordered` → in_progress. Audited like
     *  a write — call inside the transaction that changed the item. */
    public function syncFromItems(User $actor, string $pageKey): void
    {
        // Always the last lock taken — items/reports are locked before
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
        } elseif ($live->isNotEmpty() && $live->every(fn ($s) => $s === 'approved')) {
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
                'cancelled_reason' => 'All study lines withdrawn'];
        }
        $fresh->update($fields);
        $this->status = $new;

        AuditLogger::record('update', $fresh,
            old: ['status' => $old], new: $fields,
            module: 'radiology', pageKey: $pageKey,
            reason: "Imaging order #{$fresh->id} {$old} → {$new}");
    }
}
