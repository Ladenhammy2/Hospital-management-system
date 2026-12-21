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

/** A6.5 — reference ranges: C-4's flagging rules. One row = one
 *  complete rule for a parameter: which test it overrides (null = the
 *  parameter's default everywhere), which sex (null = any), which age
 *  band in days (null = unbounded), the normal band, and the critical
 *  thresholds (A6.17's definitions folded in as columns).
 *
 *  The B6.5 resolver picks the most specific matching row —
 *  test-specific before parameter-default — and snapshots its text
 *  onto the result value (D-8), so deleting a stale band never
 *  rewrites history: `isInUse()` stays false on purpose. */
class LabReferenceRange extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'active' => 'boolean',
        'display_order' => 'integer',
        'low' => 'decimal:4',
        'high' => 'decimal:4',
        'critical_low' => 'decimal:4',
        'critical_high' => 'decimal:4',
        'age_min_days' => 'integer',
        'age_max_days' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (LabReferenceRange $m) => $m->created_by ??= Auth::id());
        static::updating(fn (LabReferenceRange $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'lab_reference_range_branch')->withTimestamps();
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

    public function parameter(): BelongsTo
    {
        return $this->belongsTo(LabTestParameter::class, 'lab_test_parameter_id');
    }

    public function labTest(): BelongsTo
    {
        return $this->belongsTo(LabTest::class);
    }

    public function gender(): BelongsTo
    {
        return $this->belongsTo(Gender::class);
    }

    /** The printed range, e.g. "12.0 – 15.0 g/dL" or "Negative". */
    public function label(): string
    {
        if ($this->text_range) {
            return $this->text_range;
        }

        $bounds = collect([$this->low, $this->high])->filter(fn ($v) => $v !== null);
        $range = $bounds->count() === 2
            ? "{$this->low} – {$this->high}"
            : ($this->low !== null ? "≥ {$this->low}" : ($this->high !== null ? "≤ {$this->high}" : '—'));

        return trim($range.' '.($this->parameter?->unit?->name ?? ''));
    }

    /** Results snapshot the range text, not the row — a stale band is
     *  always safe to delete (D-8 keeps history honest). */
    public function usageCount(): int
    {
        return 0;
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }
}
