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
