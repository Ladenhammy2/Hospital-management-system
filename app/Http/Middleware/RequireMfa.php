<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Roles flagged requires_mfa (administrators, finance approvers) must
 * enrol a TOTP authenticator before reaching any other page.
 */
class RequireMfa
{
    protected const EXEMPT_ROUTES = [
        'mfa.setup', 'mfa.enable', 'logout', 'password.change', 'password.change.update',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || $request->routeIs(...self::EXEMPT_ROUTES)) {
            return $next($request);
        }

        if ($user->requiresMfa() && ! $user->mfaEnabled()) {
            return redirect()->route('mfa.setup')->with('error', 'Two-factor authentication is required for your role.');
        }

        return $next($request);
    }
}
