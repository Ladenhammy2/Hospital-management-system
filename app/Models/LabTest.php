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

/** A6.1 — the lab test catalogue: what B5.7 orders against. Section is
 *  the lab's S-3 routing key; specimen type tells phlebotomy what to
 *  collect; turnaround + fasting feed the patient's instructions;
 *  `price` is the seed for the F-3 order-originated charge. */
class LabTest extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'active' => 'boolean',
        'fasting_required' => 'boolean',
        'restricted' => 'boolean',
        'consent_required' => 'boolean',
        'display_order' => 'integer',
        'turnaround_hours' => 'integer',
        'price' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::creating(fn (LabTest $m) => $m->created_by ??= Auth::id());
        static::updating(fn (LabTest $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'lab_test_branch')->withTimestamps();
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(LabSection::class, 'lab_section_id');
    }

    public function specimenType(): BelongsTo
    {
        return $this->belongsTo(SpecimenType::class);
    }

    /** The tube the collection slip defaults to (A6.8). */
    public function defaultContainer(): BelongsTo
    {
        return $this->belongsTo(SpecimenContainer::class, 'default_container_id');
    }

    /** The test's result form — its mapped analytes in grid order. */
    public function parameters(): BelongsToMany
    {
        return $this->belongsToMany(LabTestParameter::class, 'lab_test_parameter_map')
            ->withPivot('display_order')->withTimestamps()
            ->orderByPivot('display_order');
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
        return $this->hasMany(LabOrderItem::class);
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
