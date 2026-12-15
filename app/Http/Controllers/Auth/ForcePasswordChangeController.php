<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\PasswordHistory;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Forced password change (must_change_password flag or expiry). */
class ForcePasswordChangeController extends Controller
{
    public function edit(): Response
    {
        return Inertia::render('Auth/ForcePasswordChange');
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $user = $request->user();

        if ($user->passwordUsedBefore($validated['password'])) {
            throw ValidationException::withMessages([
                'password' => 'You cannot reuse a recent password.',
            ]);
        }

        PasswordHistory::create([
            'user_id' => $user->id,
            'password' => $user->password, // store the hash being replaced
        ]);

        $user->forceFill([
            'password' => $validated['password'],
            'must_change_password' => false,
            'password_changed_at' => now(),
            'failed_attempts' => 0,
            'locked_until' => null,
        ])->save();

        $this->revokeOtherSessions($request);

        AuditLogger::record('update', $user, module: 'auth', pageKey: 'password.change', reason: 'Password changed (forced)');

        $request->session()->regenerate();

        return redirect()->route('dashboard')->with('success', 'Password updated.');
    }

    /** Invalidate this user's other sessions (database session driver). */
    protected function revokeOtherSessions(Request $request): void
    {
        DB::table('sessions')
            ->where('user_id', $request->user()->id)
            ->where('id', '!=', $request->session()->getId())
            ->delete();
    }
}
