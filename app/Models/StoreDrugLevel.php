<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/** A8.20 — per-store min/max stock levels: the store row overrides the
 *  drug's global `reorder_level` — NULL min falls back to the drug. */
class StoreDrugLevel extends Model
{
    use BelongsToCompany;

    protected $guarded = ['id', 'company_id'];

    protected $casts = ['min_level' => 'decimal:3', 'max_level' => 'decimal:3'];

    protected static function booted(): void
    {
        static::creating(fn (StoreDrugLevel $m) => $m->created_by ??= Auth::id());
        static::updating(fn (StoreDrugLevel $m) => $m->updated_by = Auth::id());
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function drug(): BelongsTo
    {
        return $this->belongsTo(Drug::class);
    }
}
