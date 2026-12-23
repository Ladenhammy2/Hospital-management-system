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

/** One dispensed line. `unit_price`/`line_total` snapshot the charge at
 *  post time. `substituted_for_item_id` links a B8.4 substitution back
 *  to the original line — the invoice always prices the drug actually
 *  handed over. `pick_reason` is the audited FEFO-override reason (I-2).
 *  `counselling_*` carries the B8.8 counselling record. */
class DispensationItem extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['dispensed', 'returned', 'substituted'];

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected $casts = [
        'quantity' => 'decimal:2',
        'dose_amount' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'line_total' => 'decimal:2',
        'returned_qty' => 'decimal:2',
        'counselled_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(fn (DispensationItem $m) => $m->created_by ??= Auth::id());
        static::updating(fn (DispensationItem $m) => $m->updated_by = Auth::id());
    }

    public function dispensation(): BelongsTo
    {
        return $this->belongsTo(Dispensation::class);
    }

    public function prescriptionItem(): BelongsTo
    {
        return $this->belongsTo(PrescriptionItem::class);
    }

    public function drug(): BelongsTo
    {
        return $this->belongsTo(Drug::class);
    }

    public function frequency(): BelongsTo
    {
        return $this->belongsTo(Frequency::class);
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(AdministrationRoute::class);
    }

    public function substitutedFor(): BelongsTo
    {
        return $this->belongsTo(DispensationItem::class, 'substituted_for_item_id');
    }

    public function batchPicks(): HasMany
    {
        return $this->hasMany(DispensationItemBatch::class);
    }

    public function counselledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'counselled_by');
    }

    public function drugLabel(): string
    {
        return $this->drug ? $this->drug->label() : ($this->other_drug ?? '—');
    }
}
