<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A1.7 — append-only, hash-chained audit trail.
 * Rows can never be updated or deleted through the application.
 */
#[Fillable([
    'company_id', 'branch_id', 'user_id', 'module', 'page_key', 'action',
    'record_type', 'record_id', 'old_values', 'new_values', 'reason',
    'ip', 'user_agent', 'prev_hash', 'entry_hash', 'created_at',
])]
class AuditEntry extends Model
{
    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit entries are immutable.'));
        static::deleting(fn () => throw new LogicException('Audit entries are immutable.'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    protected function casts(): array
    {
        return [
            'old_values' => 'array',
            'new_values' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
