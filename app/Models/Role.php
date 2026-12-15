<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'is_system', 'data_scope', 'landing_page', 'requires_mfa', 'description', 'active'])]
class Role extends Model
{
    use BelongsToCompany;

    public const SCOPE_OWN = 'own';
    public const SCOPE_DEPARTMENT = 'department';
    public const SCOPE_FACILITY = 'facility';
    public const SCOPE_ALL = 'all';

    public const SCOPES = [
        self::SCOPE_OWN,
        self::SCOPE_DEPARTMENT,
        self::SCOPE_FACILITY,
        self::SCOPE_ALL,
    ];

    public function permissions(): HasMany
    {
        return $this->hasMany(RolePermission::class);
    }

    /** The seeded all-powerful role — only its holders may manage it. */
    public function isAdministrator(): bool
    {
        return $this->is_system && $this->name === 'Administrator';
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }

    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
            'requires_mfa' => 'boolean',
            'active' => 'boolean',
        ];
    }
}
