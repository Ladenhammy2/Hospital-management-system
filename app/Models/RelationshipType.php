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

/** A4.12 — Relationship type master row; inverse_id pairs Parent↔Child. */
class RelationshipType extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $guarded = ['id', 'company_id'];

    protected $casts = [
        'active' => 'boolean',
        'can_be_nok' => 'boolean',
        'can_be_guarantor' => 'boolean',
        'display_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (RelationshipType $m) => $m->created_by ??= Auth::id());
        static::updating(fn (RelationshipType $m) => $m->updated_by = Auth::id());
    }

    public function inverse(): BelongsTo
    {
        return $this->belongsTo(RelationshipType::class, 'inverse_id');
    }

    public function inverseOf(): HasMany
    {
        return $this->hasMany(RelationshipType::class, 'inverse_id');
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'relationship_type_branch')->withTimestamps();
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

    /** Types referenced as another row's inverse cannot be deleted. */
    public function usageCount(): int
    {
        return $this->inverseOf()->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }
}
