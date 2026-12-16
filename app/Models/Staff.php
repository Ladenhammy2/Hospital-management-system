<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A3.1 — Staff/employee master. The register everything HR hangs
 *  off: designation (A3.2) drives classification + clinical flag,
 *  optional user-account link lets a staff record ride RBAC, and
 *  doctor profiles (A3.4) + schedules (A3.5) key off this row. */
#[Fillable([
    'code', 'name', 'description', 'designation_id', 'department_id',
    'gender_id', 'employment_type', 'employment_status', 'date_joined',
    'phone', 'email', 'id_number', 'license_no', 'user_id',
    'display_order', 'active',
])]
class Staff extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public const EMPLOYMENT_TYPES = ['permanent', 'contract', 'locum', 'intern', 'volunteer'];

    public const EMPLOYMENT_STATUSES = ['active', 'on_leave', 'suspended', 'exited'];

    protected $table = 'staff';

    public function designation(): BelongsTo
    {
        return $this->belongsTo(Designation::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function gender(): BelongsTo
    {
        return $this->belongsTo(Gender::class);
    }

    /** Optional linked login account (one user ↔ one staff record). */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** A3.4 — the clinical profile layered on this staff record. */
    public function doctorProfile(): HasOne
    {
        return $this->hasOne(DoctorProfile::class);
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'staff_branch')->withTimestamps();
    }

    protected static function booted(): void
    {
        static::creating(fn (Staff $m) => $m->created_by ??= Auth::id());
        static::updating(fn (Staff $m) => $m->updated_by = Auth::id());
    }

    protected function casts(): array
    {
        return [
            'date_joined' => 'date',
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

    /** In-use = heading a department, or a doctor profile/schedule
     *  pointing here (A3.5 schedules join the count when they land). */
    public function usageCount(): int
    {
        return Department::withoutGlobalScopes()->where('head_staff_id', $this->id)->count()
            + DoctorProfile::withoutGlobalScopes()->where('staff_id', $this->id)->count();
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }

    /** Clinical staff = designation carries the provider-eligible flag. */
    public function isClinical(): bool
    {
        return (bool) $this->designation?->is_clinical;
    }

    public function employmentTypeLabel(): string
    {
        return ucfirst((string) $this->employment_type);
    }

    public function employmentStatusLabel(): string
    {
        return ucwords(str_replace('_', ' ', (string) $this->employment_status));
    }
}
