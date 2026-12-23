<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A2.8 — Store / stock location: main store, sub-stores and pharmacy
 *  stores that inventory (A8.x) hangs off. Sub-stores link to a parent. */
#[Fillable([
    'code', 'name', 'description', 'store_type', 'parent_id',
    'department_id', 'location', 'phone_extension', 'display_order', 'active',
    'allow_negative',
])]
class Store extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public const TYPES = ['main', 'sub', 'pharmacy', 'ward', 'procedure'];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Store::class, 'parent_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'store_branch')->withTimestamps();
    }

    /** I-9 — users explicitly assigned to act on this store. */
    public function assignedUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'store_user')->withTimestamps();
    }

    protected static function booted(): void
    {
        static::creating(fn (Store $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Store $m) => $m->updated_by = Auth::id());
        // Administrators are always store members — the strict I-9 write
        // checks still run, but admin rows are never missing.
        static::created(fn (Store $m) => \App\Support\AdminAccess::attachAdmins($m));
    }

    protected function casts(): array
    {
        return ['active' => 'boolean', 'allow_negative' => 'boolean'];
    }

    /** The branch's pharmacy store — one pharmacy-type store per branch
     *  by convention; the first active match wins. Used for "is a store
     *  configured at all?" checks — acting on it additionally needs
     *  I-9 assignment (see pharmacyForUser). */
    public static function pharmacyForBranch(?int $branchId): ?self
    {
        return static::forBranch($branchId)
            ->where('store_type', 'pharmacy')
            ->where('active', true)
            ->orderBy('display_order')
            ->orderBy('id')
            ->first();
    }

    /** B4.10 — the branch's consumables store rooms fall back to when
     *  they carry no explicit `store_id` — first active procedure-type
     *  store wins, same convention as the pharmacy store. */
    public static function procedureForBranch(?int $branchId): ?self
    {
        return static::forBranch($branchId)
            ->where('store_type', 'procedure')
            ->where('active', true)
            ->orderBy('display_order')
            ->orderBy('id')
            ->first();
    }

    /** I-9 (strict) — the pharmacy store THIS user may act on in their
     *  branch: assigned ∩ branch ∩ pharmacy ∩ active. NULL means the
     *  user holds no assignment — writes are denied, not defaulted. */
    public static function pharmacyForUser(User $user): ?self
    {
        return static::forBranch($user->branch_id)
            ->where('store_type', 'pharmacy')
            ->where('active', true)
            ->whereHas('assignedUsers', fn (Builder $q) => $q->where('users.id', $user->id))
            ->orderBy('display_order')
            ->orderBy('id')
            ->first();
    }

    /** I-9 membership check used by the stock service on every write. */
    public function hasAssignedUser(User $user): bool
    {
        return $this->assignedUsers()->where('users.id', $user->id)->exists();
    }

    public function batches(): HasMany
    {
        return $this->hasMany(PharmacyBatch::class);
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

    /** In-use = sub-stores attached or stock batches recorded. */
    public function usageCount(): int
    {
        return $this->children()->count() + $this->batches()->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }

    public function typeLabel(): string
    {
        return ucfirst((string) $this->store_type);
    }
}
