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

/** A6.4 — the analyte dictionary: one row per measurable/reportable
 *  thing (haemoglobin, glucose, organisms seen…). `value_type` picks
 *  the result grid's input — numeric | text | select — and `options`
 *  carries a select's choices as a semicolon list.
 *
 *  Parameters are shared across tests through `lab_test_parameter_map`
 *  (glucose on both FBG and RBG); the range that flags a result is
 *  resolved per test in lab_reference_ranges (C-4). */
class LabTestParameter extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public const VALUE_TYPES = ['numeric', 'text', 'select'];

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'active' => 'boolean',
        'display_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (LabTestParameter $m) => $m->created_by ??= Auth::id());
        static::updating(fn (LabTestParameter $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'lab_test_parameter_branch')->withTimestamps();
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

    public function unit(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'unit_of_measure_id');
    }

    /** Tests this parameter reports on, in each test's grid order. */
    public function labTests(): BelongsToMany
    {
        return $this->belongsToMany(LabTest::class, 'lab_test_parameter_map')
            ->withPivot('display_order')->withTimestamps()
            ->orderByPivot('display_order');
    }

    public function referenceRanges(): HasMany
    {
        return $this->hasMany(LabReferenceRange::class);
    }

    /** A select parameter's choices, in order. */
    public function optionList(): array
    {
        return collect(explode(';', (string) $this->options))
            ->map(fn ($o) => trim($o))->filter()->values()->all();
    }

    public function usageCount(): int
    {
        return $this->referenceRanges()->count() + $this->labTests()->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }
}
