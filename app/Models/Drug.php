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
        'display_order' => 'integer',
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

    /** Display label — 'Amoxicillin 250mg cap'. */
    public function label(): string
    {
        return trim($this->name
            .($this->strength ? " {$this->strength}" : '')
            .($this->dosageForm ? ' '.$this->dosageForm->name : ''));
    }
}
