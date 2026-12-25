<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A8.3 — the medicine catalogue. `allergens()` is the C-2 join:
 *  which allergens this drug can trigger (amoxicillin → penicillin).
 *  `controlled` carries the C-8 flag; `pregnancy_caution` feeds the
 *  pregnancy check. Full A8 detail (interactions, pricing, stock)
 *  lands with its own blocks. */
class Drug extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'active' => 'boolean',
        'controlled' => 'boolean',
        'pregnancy_caution' => 'boolean',
        'is_consumable' => 'boolean',
        'is_formulary' => 'boolean',
        'display_order' => 'integer',
        'cost_price' => 'decimal:2',
        'margin_percent' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::creating(fn (Drug $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Drug $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'drug_branch')->withTimestamps();
    }

    /** The allergens this drug can trigger — the C-2 check set. */
    public function allergens(): BelongsToMany
    {
        return $this->belongsToMany(Allergen::class, 'drug_allergen')->withTimestamps();
    }

    public function dosageForm(): BelongsTo
    {
        return $this->belongsTo(DosageForm::class);
    }

    // ---------- A8 drug masters (000039) ----------

    public function itemCategory(): BelongsTo
    {
        return $this->belongsTo(ItemCategory::class);
    }

    public function itemSubcategory(): BelongsTo
    {
        return $this->belongsTo(ItemSubcategory::class);
    }

    /** A8.4 — the INN behind the brand; interactions key off this. */
    public function genericName(): BelongsTo
    {
        return $this->belongsTo(GenericName::class);
    }

    public function drugClass(): BelongsTo
    {
        return $this->belongsTo(DrugClass::class);
    }

    public function manufacturer(): BelongsTo
    {
        return $this->belongsTo(Manufacturer::class);
    }

    public function storageCondition(): BelongsTo
    {
        return $this->belongsTo(StorageCondition::class);
    }

    /** A8.12 — the stock-keeping unit (units_of_measure, A6.6). */
    public function baseUom(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'base_uom_id');
    }

    /** A8.12 — pack/outer unit → factor × base unit. */
    public function uomConversions(): HasMany
    {
        return $this->hasMany(DrugUomConversion::class);
    }

    /** A8.12 — qty in a pack/outer unit → qty in the base unit.
     *  Base unit (or unknown uom) returns the input unchanged; a
     *  missing base_uom_id or missing conversion returns null so the
     *  caller refuses the unit rather than silently mis-converting. */
    public function toBaseQty(float $qty, ?int $uomId): ?float
    {
        if ($uomId === null || $uomId === $this->base_uom_id) {
            return $qty;
        }
        $factor = $this->uomConversions()->where('uom_id', $uomId)->value('factor');

        return $factor !== null ? $qty * (float) $factor : null;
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

    public function prescriptionItems(): HasMany
    {
        return $this->hasMany(PrescriptionItem::class);
    }

    public function usageCount(): int
    {
        return $this->prescriptionItems()->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }

    /** A8.3/B10 — keep the catalogue reference cost honest: every
     *  priced receipt writes its unit cost back, so `cost_price` is
     *  always the last cost goods actually landed at (the per-receipt
     *  truth stays on grn_items/pharmacy_batches — D-8). No-op on a
     *  null or unchanged cost. */
    public function syncCostPrice(?float $cost, ?User $actor = null, string $pageKey = 'B8.6'): void
    {
        if ($cost === null || (float) $this->cost_price === (float) $cost) {
            return;
        }

        $old = $this->cost_price;
        $this->forceFill(['cost_price' => $cost])->save();

        AuditLogger::record('update', $this,
            old: ['cost_price' => $old !== null ? (float) $old : null],
            new: ['cost_price' => (float) $cost],
            module: 'pharmacy', pageKey: $pageKey, user: $actor,
            reason: 'Reference cost refreshed from a purchase receipt');
    }

    /** Display label — 'Amoxicillin 250mg cap'. */
    public function label(): string
    {
        return trim($this->name
            .($this->strength ? " {$this->strength}" : '')
            .($this->dosageForm ? ' '.$this->dosageForm->name : ''));
    }
}
