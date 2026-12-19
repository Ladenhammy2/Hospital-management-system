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

/** B10.3 — the goods-received document. Posting it runs each line
 *  through PharmacyStockService::receiveLocked in one transaction —
 *  batch creation, FEFO data, ledger and the I-10 controlled register
 *  all inherit from the stock service. Posted = immutable (F-1). */
class GoodsReceivedNote extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['posted'];

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected $casts = ['received_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(fn (GoodsReceivedNote $m) => $m->created_by ??= Auth::id());
        static::updating(fn (GoodsReceivedNote $m) => $m->updated_by = Auth::id());
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(GrnItem::class);
    }
}
