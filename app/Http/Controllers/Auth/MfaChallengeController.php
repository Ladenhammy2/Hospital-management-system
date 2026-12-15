<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use App\Services\Totp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Second step of login — reached only after credentials verify and the
 * account holds a pending MFA user in session. TOTP or a recovery code.
 */
class MfaChallengeController extends Controller
{
    public function create(Request $request): Response|RedirectResponse
    {
        if (! $request->session()->has('mfa.user_id')) {
            return redirect()->route('login');
        }

        return Inertia::render('Auth/MfaChallenge', [
            'status' => session('status'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:20']]);

        $userId = $request->session()->get('mfa.user_id');
        $user = $userId ? User::find($userId) : null;

        if (! $user) {
            return redirect()->route('login');
        }

        $throttleKey = 'mfa:'.$user->id.'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            throw ValidationException::withMessages([
                'code' => 'Too many attempts. Please wait '.RateLimiter::availableIn($throttleKey).' seconds.',
            ]);
        }

        $code = trim((string) $request->input('code'));

        if (! $this->passes($user, $code)) {
            RateLimiter::hit($throttleKey, 60);

            throw ValidationException::withMessages(['code' => 'The provided code is invalid.']);
        }

        RateLimiter::clear($throttleKey);
        $remember = (bool) $request->session()->pull('mfa.remember', false);
        $request->session()->forget('mfa.user_id');

        LoginRequest::completeLogin($user, $remember);

        $request->session()->regenerate();

        return redirect()->intended(route('dashboard', absolute: false));
    }

    protected function passes(User $user, string $code): bool
    {
        if ($user->mfa_secret && Totp::verify($user->mfa_secret, $code)) {
            return true;
        }

        // Recovery codes are one-time — remove on use.
        $codes = collect($user->mfa_recovery_codes ?? []);

        foreach ($codes as $index => $hash) {
            if (password_verify($code, $hash)) {
                $codes->forget($index);
                $user->forceFill(['mfa_recovery_codes' => $codes->values()->all()])->save();

                return true;
            }
        }

        return false;
    }
}
