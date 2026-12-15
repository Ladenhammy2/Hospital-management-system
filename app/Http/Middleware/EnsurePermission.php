<?php

namespace App\Http\Middleware;

use App\Services\AuditLogger;
use App\Services\SecurityAlerts;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Deny-by-default page access: route must declare
 * ->middleware('permission:{pageKey},{capability}'). No matching
 * role-permission row means access is refused and audited.
 */
class EnsurePermission
{
    public function handle(Request $request, Closure $next, string $pageKey, string $capability = 'view'): Response
    {
        $user = $request->user();

        if (! $user || ! $user->hasPermission($pageKey, $capability)) {
            AuditLogger::denied($pageKey, $capability, $user);

            if ($user) {
                SecurityAlerts::raise(
                    'permission_denied',
                    'low',
                    "Access denied: {$capability} on {$pageKey}",
                    ['page_key' => $pageKey, 'capability' => $capability],
                    $user,
                );
            }

            abort(403);
        }

        return $next($request);
    }
}
