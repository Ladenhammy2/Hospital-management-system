<?php

namespace App\Http\Controllers;

use App\Http\Requests\SettingsUpdateRequest;
use App\Models\Setting;
use App\Services\AuditLogger;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Arr;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A1.6 — Password Policy & System Settings. Global values only
 * (company_id NULL); edits take effect on the next request and are
 * audited with the full old→new diff.
 */
class SettingsController extends Controller
{
    /** key => storage type */
    protected const KEYS = [
        'security.password_min_length' => 'integer',
        'security.password_require_uppercase' => 'boolean',
        'security.password_require_lowercase' => 'boolean',
        'security.password_require_number' => 'boolean',
        'security.password_require_symbol' => 'boolean',
        'security.password_expiry_days' => 'integer',
        'security.password_history' => 'integer',
        'security.password_check_breached' => 'boolean',
        'security.max_failed_attempts' => 'integer',
        'security.lockout_minutes' => 'integer',
        'security.session_idle_minutes' => 'integer',
        'security.session_absolute_minutes' => 'integer',
        'security.single_session' => 'boolean',
        'general.currency' => 'string',
        'general.currency_symbol' => 'string',
        'general.currency_decimals' => 'integer',
        'general.language' => 'string',
        'general.timezone' => 'string',
        'general.date_format' => 'string',
        'general.datetime_format' => 'string',
        'finance.year_start' => 'date',
        'finance.default_margin_percent' => 'decimal',
    ];

    public function edit(): Response
    {
        $current = [];

        foreach (self::KEYS as $key => $type) {
            $current[$key] = Setting::get($key, null);
        }

        return Inertia::render('Settings/Index', [
            'values' => $current,
            'currencies' => SettingsUpdateRequest::CURRENCIES,
            'languages' => SettingsUpdateRequest::LANGUAGES,
            'timezones' => DateTimeZone::listIdentifiers(),
            'dateFormats' => SettingsUpdateRequest::DATE_FORMATS,
            'datetimeFormats' => SettingsUpdateRequest::DATETIME_FORMATS,
        ]);
    }

    public function update(SettingsUpdateRequest $request): RedirectResponse
    {
        $flat = Arr::dot($request->validated());
        $old = [];
        $new = [];

        foreach (self::KEYS as $key => $type) {
            $value = $flat[$key] ?? false; // unchecked checkboxes arrive as false/missing

            if ($type === 'boolean') {
                $value = filter_var($value, FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
            }

            $previous = Setting::get($key, null);
            $old[$key] = $previous === null ? null : (string) $previous;
            $new[$key] = (string) $value;

            Setting::set($key, $value, null, $type, explode('.', $key)[0]);
        }

        AuditLogger::record('update', null, old: $old, new: $new, module: 'security', pageKey: 'A1.6', reason: 'System settings updated');

        return back()->with('success', 'Settings saved. Changes apply from the next request.');
    }
}
