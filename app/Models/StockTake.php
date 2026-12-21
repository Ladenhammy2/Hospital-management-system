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

/** B10.10 — a stock take / physical count over one store.
 *  open → submitted → approved, open|submitted → cancelled (D-9).
 *  Created against a snapshot of the store's batch balances; the
 *  counter fills counted_qty, submits, and a supervisor approves
 *  (Z-4 — counter ≠ approver, B10.10S override). Approving posts
 *  'adjustment' movements for every non-zero variance line. */
class StockTake extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['open', 'submitted', 'approved', 'cancelled'];
    public const ACTIVE = ['open', 'submitted'];

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected $casts = [
        'submitted_at' => 'datetime',
        'approved_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(fn (StockTake $m) => $m->created_by ??= Auth::id());
        static::updating(fn (StockTake $m) => $m->updated_by = Auth::id());
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockTakeItem::class);
    }

    public function adjustmentReason(): BelongsTo
    {
        return $this->belongsTo(StockAdjustmentReason::class, 'adjustment_reason_id');
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** Variance rollups for the page header (counted lines only). */
    public function varianceLines(): int
    {
        return $this->items()->where('variance_qty', '!=', 0)->count();
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }
}
