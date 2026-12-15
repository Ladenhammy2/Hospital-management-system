<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Idle + absolute session timeout (A1.6). Durations come from settings,
 * falling back to config/security.php defaults.
 */
class SessionTimeout
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return $next($request);
        }

        $idle = (int) Setting::get('security.session_idle_minutes', config('security.session_idle_minutes', 30));
        $absolute = (int) Setting::get('security.session_absolute_minutes', config('security.session_absolute_minutes', 720));
        $now = time();

        $idleExpired = $idle > 0
            && ($last = $request->session()->get('last_activity'))
            && ($now - $last) > $idle * 60;

        $absoluteExpired = $absolute > 0
            && ($started = $request->session()->get('session_started_at'))
            && ($now - $started) > $absolute * 60;

        if ($idleExpired || $absoluteExpired) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->with('error', 'Your session has expired. Please sign in again.');
        }

        if (! $request->session()->has('session_started_at')) {
            $request->session()->put('session_started_at', $now);
        }

        $request->session()->put('last_activity', $now);

        return $next($request);
    }
}
