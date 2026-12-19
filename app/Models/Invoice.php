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

/** B9.1 seed — minimal invoice core, created because dispensing must
 *  post the charge atomically with the stock movement (I-4). B9 builds
 *  the full billing UI on top of this. `source_type/source_id` points
 *  back at the origin document (e.g. a dispensation). Status:
 *  unpaid → part_paid → paid | cancelled (D-9). */
class Invoice extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['unpaid', 'part_paid', 'paid', 'cancelled'];

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected $casts = [
        'total' => 'decimal:2',
        'paid_total' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::creating(fn (Invoice $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Invoice $m) => $m->updated_by = Auth::id());
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function encounter(): BelongsTo
    {
        return $this->belongsTo(Encounter::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    public function balanceDue(): float
    {
        return (float) $this->total - (float) $this->paid_total;
    }

    public function isSettled(): bool
    {
        return $this->status === 'paid';
    }
}
