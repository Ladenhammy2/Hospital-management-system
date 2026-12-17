<?php

namespace App\Http\Middleware;

use App\Models\IntegrationKey;
use App\Services\SecurityAlerts;
use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** V-13/A-10 — authenticates a machine caller on an integration
 *  route: `Authorization: Bearer ik_…` resolves to an active
 *  IntegrationKey for THIS scope, and the key's pinned company +
 *  branch become the tenant context — a stolen key cannot write
 *  outside its own mapping. Failures raise a security alert and get
 *  a generic 401 with a correlation id (V-10); the token is hashed
 *  at rest, never logged. */
class EnsureIntegrationKey
{
    public function handle(Request $request, Closure $next, string $scope): Response
    {
        $token = (string) $request->bearerToken();
        $key = $token !== ''
            ? IntegrationKey::withoutGlobalScopes()
                ->where('scope', $scope)
                ->where('token_hash', IntegrationKey::hashToken($token))
                ->first()
            : null;

        if (! $key || ! $key->isActive()) {
            SecurityAlerts::raise('integration_auth_failed', 'high',
                "Rejected {$scope} integration call — invalid or inactive key",
                ['ip' => $request->ip(), 'path' => $request->path()]);

            return response()->json([
                'message' => 'Invalid integration credentials.',
                'correlation_id' => (string) Str::uuid(),
            ], 401);
        }

        TenantContext::set($key->company_id, $key->branch_id);
        $request->attributes->set('integration_key', $key);

        // last_used_at is the rotation officer's signal — touched at
        // most once a minute so hot analyzers don't self-throttle.
        if ($key->last_used_at === null || $key->last_used_at->diffInSeconds(now()) > 60) {
            $key->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        return $next($request);
    }
}
