<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A2.4 — Room / consultation room: bookable space under a clinic. */
#[Fillable([
    'code', 'name', 'description', 'clinic_id', 'room_type',
    'store_id', 'location', 'display_order', 'active',
])]
class Room extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public const TYPES = ['consultation', 'examination', 'procedure', 'treatment', 'theatre'];

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    /** B4.10 — the store this room draws consumables from. */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'room_branch')->withTimestamps();
    }

    protected static function booted(): void
    {
        static::creating(fn (Room $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Room $m) => $m->updated_by = Auth::id());
    }

    protected function casts(): array
    {
        return ['active' => 'boolean'];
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

    /** Appointment allocations hook in here when B2.x lands. */
    public function usageCount(): int
    {
        return 0;
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }

    public function typeLabel(): string
    {
        return ucfirst((string) $this->room_type);
    }
}
