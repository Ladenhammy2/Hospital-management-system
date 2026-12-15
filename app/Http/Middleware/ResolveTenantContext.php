<?php

namespace App\Http\Middleware;

use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resets and resolves the tenant context for every request — a stale
 * context must never leak between requests in the same PHP process
 * (test runs, Octane, queue workers).
 */
class ResolveTenantContext
{
    public function handle(Request $request, Closure $next): Response
    {
        TenantContext::flush();
        TenantContext::resolve();

        return $next($request);
    }
}
