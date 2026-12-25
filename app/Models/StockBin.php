<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A8.21 — stock bins: named shelf/put-away locations under a store
 *  (A1-A3, cold-room shelf 2…). Batches carry a nullable `bin_id`. */
class StockBin extends Model
{
    use BelongsToCompany, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    protected $casts = ['active' => 'boolean'];

    protected static function booted(): void
    {
        static::creating(fn (StockBin $m) => $m->created_by ??= Auth::id());
        static::updating(fn (StockBin $m) => $m->updated_by = Auth::id());
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function batches(): HasMany
    {
        return $this->hasMany(PharmacyBatch::class, 'bin_id');
    }

    /** In use = a batch points at the bin — deactivate instead. */
    public function isInUse(): bool
    {
        return $this->batches()->exists();
    }
}
