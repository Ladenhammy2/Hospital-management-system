<?php

namespace App\Services;

use App\Models\SecurityAlert;
use App\Models\User;
use Illuminate\Support\Facades\Request;

/** Suspicious-behaviour alerts consumed by the security officer dashboard. */
class SecurityAlerts
{
    /** @param array<string,mixed> $context */
    public static function raise(
        string $type,
        string $severity,
        string $message,
        array $context = [],
        ?User $user = null,
        ?string $subjectType = null,
        ?int $subjectId = null,
    ): SecurityAlert {
        return SecurityAlert::create([
            'type' => $type,
            'severity' => $severity,
            'user_id' => $user?->id,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'message' => $message,
            'context' => $context ?: null,
            'ip' => Request::ip(),
        ]);
    }

    /** True when the local time falls inside the after-hours window. */
    public static function isAfterHours(): bool
    {
        $now = now(config('clinic.timezone', 'Africa/Nairobi'))->format('H:i');
        $from = config('security.alert_after_hours_from', '19:00');
        $to = config('security.alert_after_hours_to', '06:00');

        return $from > $to
            ? ($now >= $from || $now < $to)
            : ($now >= $from && $now < $to);
    }

    /** Raise an after-hours alert for a successful login, once per login. */
    public static function alertIfAfterHours(User $user): void
    {
        if (static::isAfterHours()) {
            static::raise(
                'after_hours_login',
                'medium',
                'Login outside working hours',
                ['username' => $user->username ?? $user->email],
                $user,
            );
        }
    }
}
