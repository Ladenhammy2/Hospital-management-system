<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A10.3 — service points: the physical desks/counters a queue lane
 *  is called from ("Reception desk 1", "Triage room 2"). Each serves
 *  one queue `point` (a VisitService::SERVICE_FLOW lane); calls stamp
 *  `queue_tokens.counter_id` so the board knows which desk spoke.
 *  Branch-owned — a desk can't float between facilities. */
class ServicePoint extends Model
{
    use BelongsToBranch, BelongsToCompany, SoftDeletes;

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected $casts = ['active' => 'boolean'];

    protected static function booted(): void
    {
        static::creating(fn (ServicePoint $m) => $m->created_by ??= Auth::id());
        static::updating(fn (ServicePoint $m) => $m->updated_by = Auth::id());
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function tokens(): HasMany
    {
        return $this->hasMany(QueueToken::class, 'counter_id');
    }

    /** Display label for the lane this desk serves. */
    public function pointLabel(): string
    {
        return QueueToken::pointLabel($this->point);
    }

    /** In use = a token was called from the desk — deactivate instead. */
    public function isInUse(): bool
    {
        return $this->tokens()->exists();
    }
}
