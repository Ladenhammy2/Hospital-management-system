<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A3.8 — Holiday master. Company holidays by date; doctor schedules
 *  (A3.5) and appointment availability (B2.x) consult them before
 *  offering slots. recurs_yearly marks fixed repeating dates. */
#[Fillable([
    'code', 'name', 'description', 'date', 'recurs_yearly', 'colour',
    'display_order', 'active',
])]
class Holiday extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public const COLOURS = ['gray', 'blue', 'green', 'amber', 'red', 'purple'];

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'holiday_branch')->withTimestamps();
    }

    protected static function booted(): void
    {
        static::creating(fn (Holiday $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Holiday $m) => $m->updated_by = Auth::id());
    }

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'recurs_yearly' => 'boolean',
            'active' => 'boolean',
        ];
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

    /** Nothing references holidays — they're a lookup for scheduling. */
    public function usageCount(): int
    {
        return 0;
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }

    /** Date rendered in the company's configured format (e.g. 25/12/2026). */
    public function dateLabel(): string
    {
        return $this->date?->format(config('clinic.date_format', 'd/m/Y')) ?? '';
    }
}
