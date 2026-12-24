<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B13.2 — A staff leave request against an A3.7 leave type.
 *  pending → approved | rejected; pending/approved → cancelled.
 *  The supporting document lives on the private disk; its storage
 *  path is never serialised to the client (S-17) — downloads go
 *  through an authorised endpoint. */
class LeaveRequest extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['pending', 'approved', 'rejected', 'cancelled'];

    /** Statuses that hold days against the balance. */
    public const COUNTING = ['pending', 'approved'];

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected $hidden = ['attachment_path'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'date:Y-m-d',
            'ends_at' => 'date:Y-m-d',
            'days_count' => 'decimal:1',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (LeaveRequest $m) => $m->created_by ??= Auth::id());
        static::updating(fn (LeaveRequest $m) => $m->updated_by = Auth::id());
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Requests still holding days (pending or approved). */
    public function scopeCounting(Builder $q): Builder
    {
        return $q->whereIn('status', self::COUNTING);
    }

    /** Requests whose window intersects [from, to] (inclusive). */
    public function scopeOverlapping(Builder $q, string $from, string $to): Builder
    {
        return $q->whereDate('starts_at', '<=', $to)->whereDate('ends_at', '>=', $from);
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isApproved(): bool
    {
        return $this->status === 'approved';
    }

    public function hasAttachment(): bool
    {
        return filled($this->attachment_path);
    }
}
