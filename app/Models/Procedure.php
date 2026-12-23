<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A5.6 — the procedure catalogue B5.9 orders against. `category`
 *  groups the list; `theatre_required` routes theatre cases; the
 *  `consent_required` flag keeps C-1's identification chain running
 *  into the consent form; `price` seeds the F-3 charge. */
class Procedure extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    public const CATEGORIES = [
        'minor_surgical', 'dressing', 'diagnostic', 'therapeutic',
        'obstetric', 'dental', 'other',
    ];

    public const ANESTHESIA = ['none', 'local', 'regional', 'sedation', 'general'];

    protected $casts = [
        'active' => 'boolean',
        'theatre_required' => 'boolean',
        'consent_required' => 'boolean',
        'display_order' => 'integer',
        'duration_minutes' => 'integer',
        'price' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::creating(fn (Procedure $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Procedure $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'procedure_branch')->withTimestamps();
    }

    /** B4.10 — the kit map: expected consumables per procedure. */
    public function consumables(): HasMany
    {
        return $this->hasMany(ProcedureConsumable::class);
    }

    public function scopeForBranch(Builder $query, ?int $branchId): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereDoesntHave('facilities')
            ->when($branchId, fn (Builder $s) => $s->orWhereHas(
                'facilities', fn (Builder $f) => $f->where('branches.id', $branchId)
            ))
        );
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(ProcedureOrderItem::class);
    }

    public function usageCount(): int
    {
        return $this->orderItems()->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }
}
