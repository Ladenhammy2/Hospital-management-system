<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B4.5 — one nursing task on a visit. Runs pending → done |
 *  skipped (D-9 map); the completion note captures what happened
 *  or why it was skipped. Rows persist for the record. */
#[Fillable(['visit_id', 'task', 'due_at', 'status', 'completion_note', 'done_by', 'done_at'])]
class NursingTask extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const TRANSITIONS = [
        'pending' => ['done', 'skipped'],
        'done' => [],
        'skipped' => [],
    ];

    protected function casts(): array
    {
        return [
            'due_at' => 'datetime',
            'done_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (NursingTask $m) => $m->created_by ??= Auth::id());
        static::updating(fn (NursingTask $m) => $m->updated_by = Auth::id());
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
    }

    public function doneBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'done_by');
    }

    public function canTransitionTo(string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$this->status] ?? [], true);
    }

    /** Pending and past its due time — the board flags these red. */
    public function isOverdue(): bool
    {
        return $this->status === 'pending'
            && $this->due_at !== null
            && $this->due_at->isPast();
    }
}
