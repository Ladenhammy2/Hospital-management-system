<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B8 — the dispense document: one fulfilment at the pharmacy window.
 *  `prescription_id` set for Rx dispensing (B8.2), NULL for counter
 *  sales (B8.3, `buyer_name` may be free-text). `pharmacist_id` is the
 *  C-9 stamp; `witness_id` records the mandatory second signature on
 *  any document containing controlled items. Status:
 *  pending → completed → cancelled (D-9). B8.3 counter sales post
 *  `pending` — the bill exists but no stock has moved; the cashier
 *  settles it at B9.3, then the handover (`dispenseSale`) posts the
 *  stock and flips it completed. A cancel posts counter-movements. */
class Dispensation extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['pending', 'completed', 'cancelled'];

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected $casts = [
        'cancelled_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(fn (Dispensation $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Dispensation $m) => $m->updated_by = Auth::id());
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function prescription(): BelongsTo
    {
        return $this->belongsTo(Prescription::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function encounter(): BelongsTo
    {
        return $this->belongsTo(Encounter::class);
    }

    public function pharmacist(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pharmacist_id');
    }

    public function witness(): BelongsTo
    {
        return $this->belongsTo(User::class, 'witness_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(DispensationItem::class);
    }

    public function invoice(): HasMany
    {
        return $this->hasMany(Invoice::class, 'source_id')
            ->where('source_type', 'dispensation');
    }

    public function isCancelled(): bool
    {
        return $this->status === 'cancelled';
    }
}
