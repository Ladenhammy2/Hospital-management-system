<?php

namespace App\Http\Controllers\Security;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\Totp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** TOTP enrolment — shows the secret, confirms a code, issues recovery codes. */
class MfaSetupController extends Controller
{
    public function create(Request $request): Response
    {
        $user = $request->user();

        $props = [
            'mfaEnabled' => $user->mfaEnabled(),
            'mfaRequired' => $user->requiresMfa(),
            'recoveryCodes' => $request->session()->get('mfa.recovery_codes'),
        ];

        if (! $user->mfaEnabled()) {
            $secret = $request->session()->get('mfa.pending_secret')
                ?? tap(Totp::generateSecret(), fn ($s) => $request->session()->put('mfa.pending_secret', $s));

            $account = $user->username ?? $user->email;
            $props['secret'] = $secret;
            $props['otpauthUri'] = Totp::uri($secret, $account);
        }

        return Inertia::render('Security/MfaSetup', $props);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:10']]);

        $secret = $request->session()->get('mfa.pending_secret');

        if (! $secret || ! Totp::verify($secret, trim((string) $request->input('code')))) {
            throw ValidationException::withMessages(['code' => 'The code is invalid. Check your authenticator app and try again.']);
        }

        $codes = collect(range(1, (int) config('security.mfa_recovery_codes', 8)))
            ->map(fn () => strtoupper(Str::random(5).'-'.Str::random(5)));

        $user = $request->user();
        $user->forceFill([
            'mfa_secret' => $secret,
            'mfa_enabled_at' => now(),
            'mfa_recovery_codes' => $codes->map(fn ($c) => password_hash($c, PASSWORD_BCRYPT))->all(),
        ])->save();

        $request->session()->forget('mfa.pending_secret');
        $request->session()->flash('mfa.recovery_codes', $codes->all());

        AuditLogger::record('update', $user, module: 'security', pageKey: 'mfa.setup', reason: 'MFA enabled');

        return redirect()->route('mfa.setup')->with('success', 'Two-factor authentication enabled. Store your recovery codes safely.');
    }

    /** Reissue the recovery codes — old set is invalidated outright;
     *  the new set is flashed to the page once (hashes only persist). */
    public function regenerate(Request $request): RedirectResponse
    {
        $request->validate(['current_password' => ['required', 'current_password']]);

        $user = $request->user();

        if (! $user->mfaEnabled()) {
            abort(403);
        }

        $codes = collect(range(1, (int) config('security.mfa_recovery_codes', 8)))
            ->map(fn () => strtoupper(Str::random(5).'-'.Str::random(5)));

        $user->forceFill([
            'mfa_recovery_codes' => $codes->map(fn ($c) => password_hash($c, PASSWORD_BCRYPT))->all(),
        ])->save();

        $request->session()->flash('mfa.recovery_codes', $codes->all());

        AuditLogger::record('update', $user, module: 'security', pageKey: 'mfa.setup', reason: 'MFA recovery codes regenerated');

        return redirect()->route('mfa.setup')->with('success', 'New recovery codes issued — the old set no longer works. Store them safely.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $request->validate(['current_password' => ['required', 'current_password']]);

        $user = $request->user();
        $user->forceFill([
            'mfa_secret' => null,
            'mfa_enabled_at' => null,
            'mfa_recovery_codes' => null,
        ])->save();

        AuditLogger::record('update', $user, module: 'security', pageKey: 'mfa.setup', reason: 'MFA disabled');

        return redirect()->route('mfa.setup')->with('success', 'Two-factor authentication disabled.');
    }
}
