<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\Company;
use Illuminate\Support\Facades\Auth;

/**
 * Resolves the current company/branch context for scoping.
 * All tenant-scoped queries read from here via the global scopes.
 */
class TenantContext
{
    protected static ?int $companyId = null;
    protected static ?int $branchId = null;
    protected static bool $resolved = false;

    public static function resolve(): void
    {
        if (static::$resolved) {
            return;
        }

        // Guard before Auth::user() — fetching the user runs through
        // the same scopes, which must see an empty context (no constraint)
        // rather than recursing back into this method.
        static::$resolved = true;

        $user = Auth::user();

        if ($user) {
            static::$companyId = $user->company_id;
            static::$branchId = $user->branch_id;
        }
    }

    public static function set(?int $companyId, ?int $branchId): void
    {
        static::$companyId = $companyId;
        static::$branchId = $branchId;
        static::$resolved = true;
    }

    public static function companyId(): ?int
    {
        static::resolve();

        return static::$companyId;
    }

    public static function branchId(): ?int
    {
        static::resolve();

        return static::$branchId;
    }

    public static function company(): ?Company
    {
        $id = static::companyId();

        return $id ? Company::find($id) : null;
    }

    public static function branch(): ?Branch
    {
        $id = static::branchId();

        return $id ? Branch::find($id) : null;
    }

    public static function flush(): void
    {
        static::$companyId = null;
        static::$branchId = null;
        static::$resolved = false;
    }
}
