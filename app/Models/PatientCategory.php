<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A4.14 — Patient category: the group a patient belongs to for
 *  pricing and policy. requires_sponsor is enforced at registration;
 *  requires_approval gates category changes in B1.9. */
class PatientCategory extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public const PAYER_TYPES = ['self', 'employer', 'insurer', 'government', 'charity'];

    public const COLOURS = ['gray', 'blue', 'green', 'amber', 'red', 'purple'];

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'active' => 'boolean',
        'requires_sponsor' => 'boolean',
        'requires_approval' => 'boolean',
        'default_discount_pct' => 'decimal:2',
        'margin_percent' => 'decimal:2',
        'display_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (PatientCategory $m) => $m->created_by ??= Auth::id());
        static::updating(fn (PatientCategory $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'patient_category_branch')->withTimestamps();
    }

    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class, 'default_price_list_id');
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

    /** B1.1 hook: patient references plug in here when patients exist. */
    public function usageCount(): int
    {
        return 0;
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }
}
