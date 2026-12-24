<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A9.14 — Fiscal years & periods master: start/end dates and open/closed
 *  status. Financial transactions cannot be posted into closed periods (F-7). */
class FiscalPeriod extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['open', 'closed'];

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'starts_at' => 'date:Y-m-d',
            'ends_at' => 'date:Y-m-d',
            'closed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (FiscalPeriod $m) => $m->created_by ??= Auth::id());
        static::updating(fn (FiscalPeriod $m) => $m->updated_by = Auth::id());
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'fiscal_period_branch')->withTimestamps();
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    public function isClosed(): bool
    {
        return $this->status === 'closed';
    }

    /** Find an open fiscal period containing the given date. */
    public function scopeForDate(Builder $query, Carbon|string $date): Builder
    {
        $d = is_string($date) ? Carbon::parse($date)->toDateString() : $date->toDateString();

        return $query->where('starts_at', '<=', $d)
            ->where('ends_at', '>=', $d)
            ->where('status', 'open');
    }

    public function scopeForBranch(Builder $query, ?int $branchId): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereDoesntHave('facilities')
            ->when($branchId, fn (Builder $s) => $s->orWhereHas(
                'facilities', fn (Builder $f) => $f->where('branches.id', $branchId)
            ))
        );
    }

    public function isInUse(): bool
    {
        if (Schema::hasTable('journal_entries') && DB::table('journal_entries')->where('fiscal_period_id', $this->id)->exists()) {
            return true;
        }

        return false;
    }
}
