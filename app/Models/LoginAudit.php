<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** A1.5 — read-only login/session log. logout_at may be set once; rows never delete. */
#[Fillable([
    'user_id', 'username_typed', 'login_at', 'logout_at', 'ip',
    'user_agent', 'result', 'session_id',
])]
class LoginAudit extends Model
{
    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Login audits are immutable.'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return [
            'login_at' => 'datetime',
            'logout_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
