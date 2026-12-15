<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'type', 'severity', 'user_id', 'subject_type', 'subject_id',
    'message', 'context', 'ip', 'status', 'acknowledged_by', 'acknowledged_at',
])]
class SecurityAlert extends Model
{
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return [
            'context' => 'array',
            'acknowledged_at' => 'datetime',
        ];
    }
}
