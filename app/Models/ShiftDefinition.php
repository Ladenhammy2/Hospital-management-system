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

/** A3.6 — Shift definition master. Named time templates (Morning
 *  08:00–14:00, Night 22:00–06:00) reused by doctor schedules (A3.5)
 *  and rosters. end <= start means the shift crosses midnight. */
#[Fillable([
    'code', 'name', 'description', 'start_time', 'end_time', 'break_minutes',
    'colour', 'display_order', 'active',
])]
class ShiftDefinition extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public const COLOURS = ['gray', 'blue', 'green', 'amber', 'red', 'purple'];

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'shift_definition_branch')->withTimestamps();
    }

    protected static function booted(): void
    {
        static::creating(fn (ShiftDefinition $m) => $m->created_by ??= Auth::id());
        static::updating(fn (ShiftDefinition $m) => $m->updated_by = Auth::id());
    }

    protected function casts(): array
    {
        return [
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

    /** In-use = doctor schedules (A3.5) citing this template — counted
     *  outside the branch scope so a hidden schedule can't dangle. */
    public function usageCount(): int
    {
        return DoctorSchedule::withoutGlobalScopes()
            ->where('shift_definition_id', $this->id)->count()
            // B13.3 — rostered shifts pin the template too (D-7).
            + DutyRosterShift::withoutGlobalScopes()
                ->where('shift_definition_id', $this->id)->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }

    /** The window crosses midnight when the end isn't after the start. */
    public function crossesMidnight(): bool
    {
        return (string) $this->end_time <= (string) $this->start_time;
    }

    /** "08:00 – 14:00" or "22:00 – 06:00 (+1)" for overnight shifts. */
    public function timeRange(): string
    {
        $range = substr((string) $this->start_time, 0, 5).' – '.substr((string) $this->end_time, 0, 5);

        return $this->crossesMidnight() ? $range.' (+1)' : $range;
    }

    /** Paid minutes in the window minus the break deduction. */
    public function workingMinutes(): int
    {
        $start = (int) substr((string) $this->start_time, 0, 2) * 60 + (int) substr((string) $this->start_time, 3, 2);
        $end = (int) substr((string) $this->end_time, 0, 2) * 60 + (int) substr((string) $this->end_time, 3, 2);
        $span = $end - $start;
        if ($span <= 0) {
            $span += 1440;
        }

        return max(0, $span - (int) $this->break_minutes);
    }

    /** "6h 30m" — list label for the paid window. */
    public function workingLabel(): string
    {
        $m = $this->workingMinutes();

        return intdiv($m, 60).'h '.str_pad((string) ($m % 60), 2, '0', STR_PAD_LEFT).'m';
    }
}
