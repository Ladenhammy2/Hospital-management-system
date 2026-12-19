<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B3.x — a visit's slot in one service-point queue for a day.
 *  token_number is the daily counter per facility+service point,
 *  issued through queue_counters' row lock (D-10-style atomicity);
 *  label() renders the display token patients see (e.g. T-03). */
#[Fillable([
    'visit_id', 'service_point', 'token_number', 'queue_date',
    'status', 'called_at', 'started_at', 'done_at', 'recall_count',
])]
class QueueToken extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const SERVICE_POINTS = [
        'reception', 'triage', 'consultation', 'lab', 'radiology',
        'pharmacy', 'billing',
    ];

    public const STATUSES = [
        'waiting', 'called', 'in_service', 'done', 'skipped', 'no_answer',
    ];

    /** Letter shown on the board + printed slips per service point. */
    public const PREFIXES = [
        'reception' => 'Q', 'triage' => 'T', 'consultation' => 'C',
        'lab' => 'L', 'radiology' => 'R', 'pharmacy' => 'P', 'billing' => 'B',
    ];

    protected function casts(): array
    {
        return [
            'queue_date' => 'date',
            'called_at' => 'datetime',
            'started_at' => 'datetime',
            'done_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (QueueToken $m) => $m->created_by ??= Auth::id());
        static::updating(fn (QueueToken $m) => $m->updated_by = Auth::id());
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
    }

    public function label(): string
    {
        return (self::PREFIXES[$this->service_point] ?? 'Q')
            .'-'.str_pad((string) $this->token_number, 2, '0', STR_PAD_LEFT);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['waiting', 'called', 'in_service'], true);
    }

    /** B4.2 — clinical queue order: emergency → urgent → routine →
     *  unassessed, then token order within a band. A correlated
     *  subquery reads the visit's priority — no join, so callers
     *  keep their unqualified where('status', …) filters. */
    public function scopeOrderByVisitPriority(Builder $q): void
    {
        $q->orderByRaw(
            '(SELECT '.Visit::PRIORITY_ORDER_SQL.' FROM visits WHERE visits.id = queue_tokens.visit_id) DESC'
        )->orderBy('queue_tokens.token_number');
    }
}
