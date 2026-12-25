<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A8.11 — durations: the course-length presets the Rx composer
 *  offers ("7 days", "1 month" → days). Picking one fills
 *  duration_days — the snapshot stays the number, not the row. */
class Duration extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    protected $casts = ['active' => 'boolean', 'display_order' => 'integer', 'days' => 'integer'];

    protected static function booted(): void
    {
        static::creating(fn (Duration $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Duration $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'duration_branch')->withTimestamps();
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

    /** In use = a written prescription carries exactly this day count.
     *  (Loose match — duration_days snapshots the number, so a shared
     *  count is shared evidence, not a link.) */
    public function isInUse(): bool
    {
        return PrescriptionItem::where('duration_days', $this->days)->exists();
    }
}
