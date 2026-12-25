<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Setting;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B3.x — a visit's slot in one service-point queue for a day.
 *  token_number is the daily counter per facility+service point,
 *  issued through queue_counters' row lock (D-10-style atomicity);
 *  label() renders the display token patients see (e.g. T-03). */
#[Fillable([
    'visit_id', 'service_point', 'counter_id', 'token_number', 'queue_date',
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

    /** A10.2 — per-company lane config read through the Setting table
     *  (key `queue.service_points`). Returns {point: {enabled, label,
     *  prefix}} — absent rows mean built-in defaults: enabled,
     *  ucfirst'd key, PREFIXES letter. The configurable universe is
     *  `VisitService::SERVICE_FLOW`'s keys — the lanes with calling
     *  behaviour behind them; SERVICE_POINTS' extra names are future
     *  lanes that can't be enabled until their flow ships. */
    public static function pointConfig(?int $companyId = null): array
    {
        $stored = Setting::get('queue.service_points', [], $companyId);
        $config = [];

        foreach (array_keys(\App\Services\VisitService::SERVICE_FLOW) as $point) {
            $row = is_array($stored[$point] ?? null) ? $stored[$point] : [];
            $config[$point] = [
                'enabled' => (bool) ($row['enabled'] ?? true),
                'label' => trim((string) ($row['label'] ?? ''))
                    ?: ucfirst(str_replace('_', ' ', $point)),
                'prefix' => strtoupper(substr(
                    trim((string) ($row['prefix'] ?? '')) ?: static::PREFIXES[$point], 0, 3)),
            ];
        }

        return $config;
    }

    /** A10.2 — the points the desk/board may mint and call right now. */
    public static function enabledPoints(?int $companyId = null): array
    {
        return array_keys(array_filter(static::pointConfig($companyId), fn ($p) => $p['enabled']));
    }

    public static function pointEnabled(string $point, ?int $companyId = null): bool
    {
        return (bool) (static::pointConfig($companyId)[$point]['enabled'] ?? false);
    }

    public static function pointLabel(string $point, ?int $companyId = null): string
    {
        return static::pointConfig($companyId)[$point]['label']
            ?? ucfirst(str_replace('_', ' ', $point));
    }

    /** A10.2 — {key,label} pairs for the desk's point tabs. */
    public static function pointOptions(?int $companyId = null): array
    {
        return collect(static::pointConfig($companyId))
            ->filter(fn ($p) => $p['enabled'])
            ->map(fn ($p, $key) => ['key' => $key, 'label' => $p['label']])
            ->values()->all();
    }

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

    /** A10.3 — the physical desk that announced this token. */
    public function counter(): BelongsTo
    {
        return $this->belongsTo(ServicePoint::class, 'counter_id');
    }

    public function label(): string
    {
        $prefix = static::pointConfig($this->company_id)[$this->service_point]['prefix']
            ?? 'Q';

        return $prefix.'-'.str_pad((string) $this->token_number, 2, '0', STR_PAD_LEFT);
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
