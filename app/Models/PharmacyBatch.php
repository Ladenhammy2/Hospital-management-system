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

/** B8 — one batch of a drug in a store: expiry + quarantine state.
 *  Balance is NOT stored here — it is derived from
 *  pharmacy_stock_movements (I-1). `quarantined` blocks issuing (I-2). */
class PharmacyBatch extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected $casts = [
        'expires_at' => 'date',
        'received_at' => 'date',
        'unit_cost' => 'decimal:2',
        'quarantined' => 'boolean',
        'active' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(fn (PharmacyBatch $m) => $m->created_by ??= Auth::id());
        static::updating(fn (PharmacyBatch $m) => $m->updated_by = Auth::id());
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function drug(): BelongsTo
    {
        return $this->belongsTo(Drug::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** A8.21 — the shelf/put-away location within the store. */
    public function bin(): BelongsTo
    {
        return $this->belongsTo(StockBin::class, 'bin_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(PharmacyStockMovement::class);
    }

    /** Ledger-derived balance for this batch (I-1). */
    public function balance(): float
    {
        return (float) $this->movements()->sum('quantity');
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /** I-2 — expired and quarantined stock can never be issued. */
    public function isIssuable(): bool
    {
        return $this->active && !$this->quarantined && !$this->isExpired();
    }
}
