<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/** B13.2 — Yearly leave entitlement per staff + leave type. Holds the
 *  INPUTS only (entitlement, carry-forward, manual adjustment). Taken,
 *  pending and remaining days are always derived from leave_requests
 *  (F-10) — never typed. Year attribution follows the request's
 *  start date. */
class LeaveBalance extends Model
{
    use BelongsToCompany, HasFactory;

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'entitled_days' => 'decimal:1',
            'carried_forward_days' => 'decimal:1',
            'manual_adjustment_days' => 'decimal:1',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (LeaveBalance $m) => $m->created_by ??= Auth::id());
        static::updating(fn (LeaveBalance $m) => $m->updated_by = Auth::id());
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    /** Entitlement + carry-forward + adjustment (adjustment may be negative). */
    public function totalEntitlement(): float
    {
        return round((float) $this->entitled_days + (float) $this->carried_forward_days
            + (float) $this->manual_adjustment_days, 1);
    }

    public function takenDays(): float
    {
        return $this->sumDays('approved');
    }

    public function pendingDays(): float
    {
        return $this->sumDays('pending');
    }

    /** What can still be requested: entitlement − approved − pending. */
    public function remainingDays(): float
    {
        return round($this->totalEntitlement() - $this->takenDays() - $this->pendingDays(), 1);
    }

    protected function sumDays(string $status): float
    {
        return round((float) LeaveRequest::query()
            ->withoutGlobalScope(\App\Scopes\BranchScope::class) // staff are company-level; leave may be filed at any branch
            ->where('company_id', $this->company_id)
            ->where('staff_id', $this->staff_id)
            ->where('leave_type_id', $this->leave_type_id)
            ->where('status', $status)
            ->whereYear('starts_at', $this->year)
            ->sum('days_count'), 1);
    }
}
