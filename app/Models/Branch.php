<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['company_id', 'name', 'code', 'email', 'phone', 'address', 'is_main', 'is_active'])]
class Branch extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected function casts(): array
    {
        return [
            'is_main' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /** Users whose DEFAULT branch is this one. */
    public function defaultUsers(): HasMany
    {
        return $this->hasMany(User::class, 'default_branch_id');
    }

    /** Users assigned to work here (branch_user, A1.1 facilities). */
    public function assignedUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'branch_user')->withTimestamps();
    }

    public function visits(): HasMany
    {
        return $this->hasMany(Visit::class);
    }

    /** Encounters still open (started, never ended). */
    public function openEncounters(): HasMany
    {
        return $this->hasMany(Encounter::class)->whereNull('ended_at');
    }

    /** Cashier shifts still open. */
    public function openShifts(): HasMany
    {
        return $this->hasMany(CashierShift::class)->where('status', 'open');
    }

    /** Masters/facilities linked through their *_branch pivots —
     *  a presence check for the delete guard. */
    public function children(): BelongsToMany
    {
        return $this->belongsToMany(Department::class, 'department_branch');
    }

    /** A4.11 — the administrative locations this facility sits in;
     *  `locations.moh_code` is the MoH/DHIS2 orgUnit mapping (B14.10). */
    public function locations(): BelongsToMany
    {
        return $this->belongsToMany(Location::class, 'location_branch')->withTimestamps();
    }

    protected static function booted(): void
    {
        // A1.1 — administrators hold facility access by default.
        static::created(fn (Branch $m) => \App\Support\AdminAccess::attachAdmins($m));
    }
}
