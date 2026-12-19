<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** B10.8 — the department indent: an internal pull request. The dept
 *  asks, the store approves (Z-4) and issues FEFO `issue` movements.
 *  Status: draft → submitted → approved → issued|part_issued → closed;
 *  rejected/cancelled are terminals. */
class DepartmentIndent extends Model
{
    use BelongsToBranch, BelongsToCompany, SoftDeletes;

    public const STATUSES = ['draft', 'submitted', 'approved', 'rejected',
        'issued', 'part_issued', 'closed', 'cancelled'];

    protected $guarded = ['id', 'company_id', 'branch_id'];

    protected function casts(): array
    {
        return [
            'needed_by' => 'date',
            'approved_at' => 'datetime',
            'closed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (DepartmentIndent $m) => $m->created_by ??= Auth::id());
        static::updating(fn (DepartmentIndent $m) => $m->updated_by = Auth::id());
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(DepartmentIndentItem::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** Still workable: the store can issue against these. */
    public function isIssuable(): bool
    {
        return in_array($this->status, ['approved', 'part_issued'], true);
    }

    /** Outstanding qty across all lines. */
    public function openQty(): float
    {
        return $this->items->sum(fn ($i) => max(0, (float) $i->qty_requested - (float) $i->qty_issued));
    }
}
