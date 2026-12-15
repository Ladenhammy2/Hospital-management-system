<?php

namespace App\Models\Concerns;

use App\Models\Branch;
use App\Scopes\BranchScope;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Add to every model that must be scoped to the current branch.
 * Filters all queries by branch_id and auto-assigns it on create.
 */
trait BelongsToBranch
{
    public static function bootBelongsToBranch(): void
    {
        static::addGlobalScope(new BranchScope);

        static::creating(function ($model) {
            if (empty($model->branch_id) && TenantContext::branchId()) {
                $model->branch_id = TenantContext::branchId();
            }
        });
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
