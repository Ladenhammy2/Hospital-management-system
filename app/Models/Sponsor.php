<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B1.8 — sponsor/insurer registry. Master shape (code/name/active/
 * facilities/soft delete); linked to patients via patient_sponsors. */
class Sponsor extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public const TYPES = ['insurer', 'employer', 'government', 'charity'];

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'active' => 'boolean',
        'requires_preauth' => 'boolean',
        'display_order' => 'integer',
        'copay_pct' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::creating(fn (Sponsor $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Sponsor $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'sponsor_branch')->withTimestamps();
    }

    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class, 'default_price_list_id');
    }

    public function patientLinks(): HasMany
    {
        return $this->hasMany(PatientSponsor::class);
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

    /** In-use = at least one live patient link. */
    public function usageCount(): int
    {
        return $this->patientLinks()->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }

    public function typeLabel(): string
    {
        return ucfirst((string) $this->sponsor_type);
    }
}
