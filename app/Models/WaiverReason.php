<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A9.10 — waiver / exemption reasons for `invoice_discounts.reason`
 *  (kind = waiver). `requires_approval` marks reasons that must always
 *  ride the Z-4 two-person approval — every discount already does today,
 *  so the flag is forward config, never a bypass. */
class WaiverReason extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'active' => 'boolean',
        'requires_approval' => 'boolean',
        'display_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (WaiverReason $m) => $m->created_by ??= Auth::id());
        static::updating(fn (WaiverReason $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'waiver_reasons_branch')->withTimestamps();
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

    public function isInUse(): bool
    {
        return InvoiceDiscount::where('kind', 'waiver')->where('reason', $this->name)->exists();
    }
}
