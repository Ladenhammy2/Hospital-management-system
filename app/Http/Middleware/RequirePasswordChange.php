<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Force a password change when the account requires it (A1.1
 * must_change_password) or the password has expired (A1.6 expiry days).
 */
class RequirePasswordChange
{
    protected const EXEMPT_ROUTES = [
        'password.change', 'password.change.update', 'logout',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || $request->routeIs(...self::EXEMPT_ROUTES)) {
            return $next($request);
        }

        if ($user->must_change_password || static::passwordExpired($user)) {
            return redirect()->route('password.change');
        }

        return $next($request);
    }

    protected static function passwordExpired($user): bool
    {
        $days = (int) Setting::get('security.password_expiry_days', config('security.password_expiry_days', 0));

        if ($days < 1) {
            return false;
        }

        $changedAt = $user->password_changed_at ?? $user->created_at;

        return ! $changedAt || $changedAt->addDays($days)->isPast();
    }
}
