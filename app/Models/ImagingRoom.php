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

/** A7.6 — room/resource booking (radiology phase-2): one procedure
 *  room, usually bound to a modality (CT-1, US-2); a null modality
 *  room accepts any study. The desk picks it at schedule time and the
 *  service refuses overlapping slots on the same room. */
class ImagingRoom extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'active' => 'boolean',
        'display_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (ImagingRoom $m) => $m->created_by ??= Auth::id());
        static::updating(fn (ImagingRoom $m) => $m->updated_by = Auth::id());
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'imaging_room_branch')->withTimestamps();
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

    public function modality(): BelongsTo
    {
        return $this->belongsTo(ImagingModality::class, 'imaging_modality_id');
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(ImagingOrderItem::class, 'imaging_room_id');
    }

    /** Studies this room can host — null modality = shared room. */
    public function accepts(?int $modalityId): bool
    {
        return $this->imaging_modality_id === null
            || $this->imaging_modality_id === $modalityId;
    }

    public function isInUse(): bool
    {
        return $this->bookings()->exists();
    }
}
