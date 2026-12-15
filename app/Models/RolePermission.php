<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'role_id', 'page_key', 'can_view', 'can_create', 'can_edit',
    'can_void', 'can_approve', 'can_export', 'limit_value',
])]
class RolePermission extends Model
{
    public const CAPABILITIES = [
        'view', 'create', 'edit', 'void', 'approve', 'export',
    ];

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    protected function casts(): array
    {
        return [
            'can_view' => 'boolean',
            'can_create' => 'boolean',
            'can_edit' => 'boolean',
            'can_void' => 'boolean',
            'can_approve' => 'boolean',
            'can_export' => 'boolean',
            'limit_value' => 'decimal:2',
        ];
    }
}
