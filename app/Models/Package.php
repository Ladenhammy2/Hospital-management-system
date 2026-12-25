<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A9.21 — a package: a bundle of service items charged as ONE invoice
 *  line. `price` set = flat bundle price; NULL = the bundle's worth is
 *  the sum of component resolved prices. Charge-time expansion writes
 *  the priced header line plus zero-price component detail rows (each
 *  stamped package_id + source package_item). */
class Package extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'price' => 'decimal:2',
        'active' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(fn (Package $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Package $m) => $m->updated_by = Auth::id());
    }

    public function items(): HasMany
    {
        return $this->hasMany(PackageItem::class)->orderBy('id');
    }

    public function serviceItems(): BelongsToMany
    {
        return $this->belongsToMany(ServiceItem::class, 'package_items')
            ->withPivot('id', 'quantity');
    }

    /** Facility restriction — empty = all facilities (I-2). */
    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'package_branch', 'package_id', 'branch_id');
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

    /** In use = charged on an invoice line (header or component). */
    public function isInUse(): bool
    {
        return InvoiceItem::where('package_id', $this->id)->exists();
    }
}
