<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/** A3.7 — Leave type master. Leave categories (annual, sick, study,
 *  maternity) carrying the paid flag, yearly entitlement and the
 *  approval/document rules schedules and HR balances consult. */
#[Fillable([
    'code', 'name', 'description', 'is_paid', 'annual_entitlement_days',
    'max_consecutive_days', 'allow_carry_forward', 'requires_approval',
    'requires_document', 'gender_id', 'display_order', 'active',
])]
class LeaveType extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    /** Optional applicability restriction (e.g. maternity → female). */
    public function gender(): BelongsTo
    {
        return $this->belongsTo(Gender::class);
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'leave_type_branch')->withTimestamps();
    }

    protected static function booted(): void
    {
        static::creating(fn (LeaveType $m) => $m->created_by ??= Auth::id());
        static::updating(fn (LeaveType $m) => $m->updated_by = Auth::id());
    }

    protected function casts(): array
    {
        return [
            'is_paid' => 'boolean',
            'allow_carry_forward' => 'boolean',
            'requires_approval' => 'boolean',
            'requires_document' => 'boolean',
            'active' => 'boolean',
        ];
    }

    /** Dropdown feeds: unrestricted rows + rows granted to the facility. */
    public function scopeForBranch(Builder $query, ?int $branchId): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereDoesntHave('facilities')
            ->when($branchId, fn (Builder $s) => $s->orWhereHas(
                'facilities', fn (Builder $f) => $f->where('branches.id', $branchId)
            ))
        );
    }

    /** In-use = leave requests citing this type — leave applications
     *  join the count once HR workflows land. */
    public function usageCount(): int
    {
        return 0;
    }

    public function isInUse(): bool
    {
        return $this->usageCount() > 0;
    }
}
