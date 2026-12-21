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
use Illuminate\Support\Facades\DB;

/** A2.1 — Department master. Company-level org unit (unique code per
 * company); the facilities pivot says which facilities it operates at
 * (empty = all). Clinical worklists, appointments and staff access all
 * resolve against this. */
#[Fillable([
    'code', 'name', 'description', 'department_type', 'serves_opd', 'serves_ipd',
    'parent_id', 'head_staff_id', 'cost_center_id', 'phone_extension',
    'location', 'display_order', 'active',
])]
class Department extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public const TYPES = ['clinical', 'diagnostic', 'support', 'administrative'];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Department::class, 'parent_id');
    }

    /** A2.2 — clinics/sub-departments hanging under this department. */
    public function clinics(): HasMany
    {
        return $this->hasMany(Clinic::class);
    }

    /** A2.7 — the GL rollup this department posts to. */
    public function costCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class);
    }

    /** A3.1 — the staff member heading this department. */
    public function headStaff(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'head_staff_id');
    }

    /** A3.1 — staff whose primary department is this one. */
    public function staff(): HasMany
    {
        return $this->hasMany(Staff::class);
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'department_branch')->withTimestamps();
    }

    /** A1.1 — staff granted access to this department (department_user). */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'department_user');
    }

    protected static function booted(): void
    {
        static::creating(fn (Department $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Department $m) => $m->updated_by = Auth::id());
        // A1.1 — administrators hold department access by default.
        static::created(fn (Department $m) => \App\Support\AdminAccess::attachAdmins($m));
    }

    protected function casts(): array
    {
        return [
            'serves_opd' => 'boolean',
            'serves_ipd' => 'boolean',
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

    /** In-use = staff assigned or child departments attached (raw pivot
     *  count — user rows must count even outside the actor's branch). */
    public function usageCount(): int
    {
        return DB::table('department_user')->where('department_id', $this->id)->count()
            + $this->children()->count()
            + $this->clinics()->count()
            + Ward::withoutGlobalScopes()->where('department_id', $this->id)->count()
            + Store::withoutGlobalScopes()->where('department_id', $this->id)->count()
            + Staff::withoutGlobalScopes()->where('department_id', $this->id)->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }

    public function typeLabel(): string
    {
        return ucfirst((string) $this->department_type);
    }
}
