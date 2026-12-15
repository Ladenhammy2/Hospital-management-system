<?php

namespace App\Models\Concerns;

use App\Models\Company;
use App\Scopes\CompanyScope;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Add to every model that must be scoped to the current company.
 * Filters all queries by company_id and auto-assigns it on create.
 */
trait BelongsToCompany
{
    public static function bootBelongsToCompany(): void
    {
        static::addGlobalScope(new CompanyScope);

        static::creating(function ($model) {
            if (empty($model->company_id) && TenantContext::companyId()) {
                $model->company_id = TenantContext::companyId();
            }
        });
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public static function withoutCompanyScope(callable $callback): mixed
    {
        return $callback(static::withoutGlobalScope(CompanyScope::class));
    }
}
