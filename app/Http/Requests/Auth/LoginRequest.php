<?php

namespace App\Http\Requests\Auth;

use App\Models\LoginAudit;
use App\Models\Setting;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SecurityAlerts;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    protected ?string $throttleKey = null;

    /** User that passed credential checks but must still complete MFA. */
    protected ?User $pendingMfaUser = null;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * The locked form posts 'email' — it accepts a username OR email
     * (the backend resolves either against the users table).
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        $typed = (string) $this->input('email');
        $user = $this->resolveUser($typed);

        if (! $user || ! Auth::getProvider()->validateCredentials($user, ['password' => $this->input('password')])) {
            RateLimiter::hit($this->throttleKey());
            $this->registerFailedAttempt($user, $typed);

            throw ValidationException::withMessages([
                'email' => trans('auth.failed'),
            ]);
        }

        // Credentials valid — account state is only revealed to the holder.
        if ($user->isLockedOut()) {
            $this->auditAttempt($user, $typed, 'locked');

            throw ValidationException::withMessages([
                'email' => 'This account is locked. Please contact an administrator.',
            ]);
        }

        if (! $user->isActive()) {
            $this->auditAttempt($user, $typed, 'disabled');

            throw ValidationException::withMessages([
                'email' => 'This account is not active. Please contact an administrator.',
            ]);
        }

        RateLimiter::clear($this->throttleKey());

        if ($user->mfaEnabled()) {
            $this->pendingMfaUser = $user;
            $this->auditAttempt($user, $typed, 'mfa_pending');

            return;
        }

        $this->completeLogin($user);
    }

    public function pendingMfaUser(): ?User
    {
        return $this->pendingMfaUser;
    }

    /** Finish a login — shared by the plain path and the MFA challenge. */
    public static function completeLogin(User $user, bool $remember = false): void
    {
        Auth::login($user, $remember);

        $user->forceFill([
            'failed_attempts' => 0,
            'locked_until' => null,
            'last_login_at' => now(),
        ])->save();

        if (Setting::get('security.single_session', config('security.single_session', false), $user->company_id)) {
            DB::table('sessions')
                ->where('user_id', $user->id)
                ->where('id', '!=', request()->session()->getId())
                ->delete();
        }

        LoginAudit::create([
            'user_id' => $user->id,
            'username_typed' => Str::limit((string) request()->input('email', $user->email), 255, ''),
            'login_at' => now(),
            'ip' => request()->ip(),
            'user_agent' => Str::limit((string) request()->userAgent(), 255, ''),
            'result' => 'success',
            'session_id' => request()->session()->getId(),
        ]);

        AuditLogger::record('login', $user, module: 'auth', pageKey: 'login');
        SecurityAlerts::alertIfAfterHours($user);
    }

    public function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'email' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    public function throttleKey(): string
    {
        return $this->throttleKey ??= Str::transliterate(Str::lower($this->string('email')).'|'.$this->ip());
    }

    /** Resolve the login field against email OR username (A1.1). */
    protected function resolveUser(string $typed): ?User
    {
        return User::query()
            ->where('email', $typed)
            ->orWhere('username', $typed)
            ->first();
    }

    /** A1.6 — account-level lockout independent of the rate limiter. */
    protected function registerFailedAttempt(?User $user, string $typed): void
    {
        $this->auditAttempt($user, $typed, 'wrong_password');

        if (! $user) {
            return;
        }

        $user->increment('failed_attempts');

        $max = (int) Setting::get('security.max_failed_attempts', config('security.max_failed_attempts', 5), $user->company_id);

        if ($user->failed_attempts >= $max) {
            $minutes = (int) Setting::get('security.lockout_minutes', config('security.lockout_minutes', 15), $user->company_id);

            $user->forceFill(['locked_until' => now()->addMinutes($minutes)])->save();

            SecurityAlerts::raise(
                'account_locked',
                'high',
                'Account locked after repeated failed logins',
                ['attempts' => $user->failed_attempts],
                $user,
            );

            event(new Lockout($this));
        }
    }

    protected function auditAttempt(?User $user, string $typed, string $result): void
    {
        LoginAudit::create([
            'user_id' => $user?->id,
            'username_typed' => Str::limit($typed, 255, ''),
            'login_at' => now(),
            'ip' => $this->ip(),
            'user_agent' => Str::limit((string) $this->userAgent(), 255, ''),
            'result' => $result,
        ]);
    }
}
