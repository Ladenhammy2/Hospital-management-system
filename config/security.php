<?php

/*
|--------------------------------------------------------------------------
| Security defaults (A1.6)
|--------------------------------------------------------------------------
| Runtime overrides live in the `settings` table under the `security.*`
| keys below (managed via the Password Policy & System Settings page).
*/

return [
    'password_min_length' => (int) env('SECURITY_PASSWORD_MIN_LENGTH', 8),
    'password_require_uppercase' => env('SECURITY_PASSWORD_UPPERCASE', true),
    'password_require_lowercase' => env('SECURITY_PASSWORD_LOWERCASE', true),
    'password_require_number' => env('SECURITY_PASSWORD_NUMBER', true),
    'password_require_symbol' => env('SECURITY_PASSWORD_SYMBOL', true),
    'password_check_breached' => env('SECURITY_PASSWORD_CHECK_BREACHED', false),
    'password_expiry_days' => (int) env('SECURITY_PASSWORD_EXPIRY_DAYS', 0), // 0 = never
    'password_history' => (int) env('SECURITY_PASSWORD_HISTORY', 5),

    'max_failed_attempts' => (int) env('SECURITY_MAX_FAILED_ATTEMPTS', 5),
    'lockout_minutes' => (int) env('SECURITY_LOCKOUT_MINUTES', 15),

    'session_idle_minutes' => (int) env('SECURITY_SESSION_IDLE_MINUTES', 30),
    'session_absolute_minutes' => (int) env('SECURITY_SESSION_ABSOLUTE_MINUTES', 720),
    'single_session' => env('SECURITY_SINGLE_SESSION', false),

    'mfa_enabled' => env('MFA_ENABLED', true), // master switch — off for local testing
    'mfa_issuer' => env('APP_NAME', 'Hospital'),
    'mfa_recovery_codes' => 8,

    // After-hours window for suspicious-access alerts (local time).
    'alert_after_hours_from' => env('SECURITY_ALERT_AFTER_HOURS_FROM', '19:00'),
    'alert_after_hours_to' => env('SECURITY_ALERT_AFTER_HOURS_TO', '06:00'),
];
