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

/** A5.9 — Vital sign type master: which measurements this clinic
 *  captures at triage (BP, pulse, temp, …). `value_kind` shapes the
 *  capture input — number (single), bp (systolic/diastolic pair),
 *  text (qualitative like AVPU). normal_min/max flag abnormal
 *  readings; they never block a save. */
class VitalSignType extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    public const VALUE_KINDS = ['number', 'bp', 'text'];

    protected $casts = [
        'active' => 'boolean',
        'display_order' => 'integer',
        'normal_min' => 'float',
        'normal_max' => 'float',
    ];

    protected static function booted(): void
    {
        static::creating(fn (VitalSignType $m) => $m->created_by ??= Auth::id());
        static::updating(fn (VitalSignType $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'vital_sign_type_branch')->withTimestamps();
    }

    /** Dropdown/capture feeds: unrestricted rows + rows granted to
     *  the facility — the standard master forBranch contract (S-7). */
    public function scopeForBranch(Builder $query, ?int $branchId): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereDoesntHave('facilities')
            ->when($branchId, fn (Builder $s) => $s->orWhereHas(
                'facilities', fn (Builder $f) => $f->where('branches.id', $branchId)
            ))
        );
    }

    public function values(): HasMany
    {
        return $this->hasMany(VitalValue::class);
    }

    /** Delete guard — a type once measured stays (D-7). */
    public function usageCount(): int
    {
        return $this->values()->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }

    /** Render one reading for display: "120/80 mmHg" | "36.6 °C" | text. */
    public function renderValue(?VitalValue $v): ?string
    {
        if (! $v) {
            return null;
        }

        return match ($this->value_kind) {
            'bp' => $v->value !== null && $v->value_2 !== null
                ? rtrim(rtrim(number_format((float) $v->value, 1), '0'), '.')
                    .'/'.rtrim(rtrim(number_format((float) $v->value_2, 1), '0'), '.')
                : null,
            'text' => $v->value_text,
            default => $v->value !== null
                ? rtrim(rtrim(number_format((float) $v->value, 1), '0'), '.')
                : null,
        };
    }

    /** Out-of-normal-range flag — hint only, never blocks saving. */
    public function isOutOfRange(?VitalValue $v): bool
    {
        if (! $v || $this->value_kind === 'text' || $v->value === null) {
            return false;
        }

        $n = (float) $v->value;

        return ($this->normal_min !== null && $n < $this->normal_min)
            || ($this->normal_max !== null && $n > $this->normal_max);
    }
}
