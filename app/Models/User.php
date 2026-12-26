<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;

#[Fillable(['name', 'username', 'email', 'phone', 'password', 'signature_path', 'company_id', 'branch_id'])]
#[Hidden(['password', 'remember_token', 'mfa_secret', 'mfa_recovery_codes'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use BelongsToBranch, BelongsToCompany, HasFactory, Notifiable, SoftDeletes;

    public const STATUS_ACTIVE = 'active';
    public const STATUS_LOCKED = 'locked';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_EXPIRED = 'expired';

    public function primaryRole(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'primary_role_id');
    }

    /** Additional roles (A1.1) — combined with the primary role. */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class);
    }

    /** Facility access (A1.1). */
    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'branch_user');
    }

    /** Department access (A1.1) — limits worklists/data. */
    public function departmentAccess(): BelongsToMany
    {
        return $this->belongsToMany(Department::class, 'department_user');
    }

    /** I-9 — stores the account may act on (stock/dispense writes). */
    /** S-9 phase-2 — modalities this radiology user may act on. */
    public function assignedModalities(): BelongsToMany
    {
        return $this->belongsToMany(ImagingModality::class, 'imaging_modality_user')->withTimestamps();
    }

    public function assignedStores(): BelongsToMany
    {
        return $this->belongsToMany(Store::class, 'store_user')->withTimestamps();
    }

    /** §3.2 phase-2 — lab sections this bench user may act on. */
    public function assignedLabSections(): BelongsToMany
    {
        return $this->belongsToMany(LabSection::class, 'lab_section_user')->withTimestamps();
    }

    public function passwordHistories(): HasMany
    {
        return $this->hasMany(PasswordHistory::class);
    }

    /**
     * Primary + additional roles, active only.
     *
     * @return Collection<int, Role>
     */
    public function allRoles(): Collection
    {
        $roles = collect();

        if ($this->primaryRole && $this->primaryRole->active) {
            $roles->push($this->primaryRole);
        }

        return $roles->merge(
            $this->roles()->where('active', true)->get()
        )->unique('id');
    }

    /**
     * Does any granted role allow $capability on $pageKey?
     * Deny by default: no matching permission row means no access.
     * The is_system Administrator is always permitted — including page
     * keys added to the matrix after the role's rows were seeded.
     */
    public function hasPermission(string $pageKey, string $capability = 'view'): bool
    {
        if ($this->isAdministrator()) {
            return true;
        }

        $column = 'can_'.$capability;

        foreach ($this->allRoles() as $role) {
            $granted = $role->permissions()
                ->where('page_key', $pageKey)
                ->where($column, true)
                ->exists();

            if ($granted) {
                return true;
            }
        }

        return false;
    }

    /**
     * Flat 'page_key.capability' slugs granted across all roles —
     * shared with the frontend for menu/button gating.
     *
     * @return array<int, string>
     */
    public function permissionSlugs(): array
    {
        // Administrators hold every configured page outright — new keys
        // appear for them without waiting on a permission-matrix save.
        if ($this->isAdministrator()) {
            return collect(config('permissions.sections'))
                ->flatMap(fn (array $section) => array_keys($section['pages']))
                ->flatMap(fn (string $key) => collect(RolePermission::CAPABILITIES)
                    ->map(fn (string $cap) => $key.'.'.$cap))
                ->unique()
                ->values()
                ->all();
        }

        return $this->allRoles()
            ->flatMap(fn (Role $role) => $role->permissions()->get())
            ->flatMap(fn (RolePermission $p) => collect(RolePermission::CAPABILITIES)
                ->filter(fn (string $cap) => $p->{'can_'.$cap})
                ->map(fn (string $cap) => $p->page_key.'.'.$cap))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Slugs of all active roles (primary + additional).
     *
     * @return array<int, string>
     */
    public function roleSlugs(): array
    {
        return $this->allRoles()->map(fn (Role $r) => \Illuminate\Support\Str::slug($r->name))->all();
    }

    /** Highest approval limit granted for a page (null = none granted). */
    public function permissionLimit(string $pageKey): ?float
    {
        $limits = $this->allRoles()
            ->flatMap(fn (Role $r) => $r->permissions()->where('page_key', $pageKey)->whereNotNull('limit_value')->pluck('limit_value'));

        return $limits->isEmpty() ? null : (float) $limits->max();
    }

    /** Widest data scope across roles (own < department < facility < all). */
    public function dataScope(): string
    {
        $rank = array_flip(Role::SCOPES);

        return $this->allRoles()
            ->map(fn (Role $r) => $r->data_scope)
            ->sortByDesc(fn (string $s) => $rank[$s] ?? 0)
            ->first() ?? Role::SCOPE_OWN;
    }

    public function requiresMfa(): bool
    {
        // The env master switch turns the whole MFA layer off (local
        // testing) without touching roles or enrolled secrets.
        if (! config('security.mfa_enabled', true)) {
            return false;
        }

        return $this->allRoles()->contains(fn (Role $r) => $r->requires_mfa);
    }

    /** Holds the seeded all-powerful Administrator role (primary or additional). */
    public function isAdministrator(): bool
    {
        return $this->allRoles()->contains(fn (Role $r) => $r->isAdministrator());
    }

    public function mfaEnabled(): bool
    {
        if (! config('security.mfa_enabled', true)) {
            return false;
        }

        return $this->mfa_enabled_at !== null && $this->mfa_secret !== null;
    }

    /** Account-level lock (A1.1/A1.6) — distinct from the login rate limiter. */
    public function isLockedOut(): bool
    {
        return $this->status === self::STATUS_LOCKED
            || ($this->locked_until !== null && $this->locked_until->isFuture());
    }

    public function isActive(): bool
    {
        if ($this->status !== self::STATUS_ACTIVE) {
            return false;
        }

        $today = today();

        return (! $this->valid_from || ! $this->valid_from->isAfter($today))
            && (! $this->valid_to || ! $this->valid_to->isBefore($today));
    }

    /** Did this plaintext password appear in the recent history? */
    public function passwordUsedBefore(string $plain): bool
    {
        $limit = (int) Setting::get('security.password_history', 5, $this->company_id);

        if ($limit < 1) {
            return false;
        }

        return $this->passwordHistories()
            ->latest('id')
            ->limit($limit)
            ->pluck('password')
            ->contains(fn (string $hash) => password_verify($plain, $hash));
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'phone' => 'encrypted',
            'valid_from' => 'date',
            'valid_to' => 'date',
            'must_change_password' => 'boolean',
            'password_changed_at' => 'datetime',
            'locked_until' => 'datetime',
            'mfa_secret' => 'encrypted',
            'mfa_recovery_codes' => 'encrypted:array',
            'mfa_enabled_at' => 'datetime',
            'last_login_at' => 'datetime',
            'failed_attempts' => 'integer',
        ];
    }
}
