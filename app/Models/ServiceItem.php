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

/** A9.1 — the chargeable service catalogue: consultations, procedures,
 *  bed-days, consumables — anything B9.1 bills that isn't a drug.
 *  `billing_trigger` arms B9.2's auto-charge (one item per company may
 *  carry each trigger: 'registration' bills at check-in, 'consult' at
 *  consultation start). Prices resolve per category+date via
 *  service_item_prices (F-2 — client prices are ignored). */
class ServiceItem extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public const TRIGGERS = ['registration', 'consult', 'consult_checkin'];

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'active' => 'boolean',
        'display_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (ServiceItem $m) => $m->created_by ??= Auth::id());
        static::updating(fn (ServiceItem $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'service_item_branch')->withTimestamps();
    }

    public function glAccount(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(GlAccount::class, 'gl_account_id');
    }

    public function category(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(ServiceCategory::class, 'service_category_id');
    }

    public function prices(): HasMany
    {
        return $this->hasMany(ServiceItemPrice::class);
    }

    public function invoiceLines(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    /** Dropdown feeds: unrestricted rows + rows granted to the facility. */
    public function scopeForBranch(Builder $query, ?int $branchId): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereDoesntHave('facilities')
            ->when($branchId, fn (Builder $s) => $s->orWhereHas(
                'facilities', fn (Builder $f) => $f->where('branches.id', $branchId)
            ))
        );
    }

    /** The item armed to auto-bill on this trigger (one per company). */
    public static function forTrigger(string $trigger): ?self
    {
        return static::where('billing_trigger', $trigger)->where('active', true)->first();
    }

    /** In use = billed on a line, priced, or bundled in a package (A9.21 —
     *  removing a component silently changes what the bundle delivers). */
    public function usageCount(): int
    {
        return $this->invoiceLines()->count() + $this->prices()->count()
            + PackageItem::where('service_item_id', $this->id)->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }

    public function triggerLabel(): string
    {
        return match ($this->billing_trigger) {
            'registration' => 'Bills at registration',
            'consult' => 'Bills at consultation',
            'consult_checkin' => 'Bills at check-in (doctor fee)',
            default => 'Manual billing only',
        };
    }
}
