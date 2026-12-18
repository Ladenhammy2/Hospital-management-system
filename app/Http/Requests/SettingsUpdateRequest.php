<?php

namespace App\Http\Requests;

use DateTimeZone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A1.6 — global password policy + system settings.
 * Allow-listed fields only; anything not declared is dropped (Z-7).
 */
class SettingsUpdateRequest extends FormRequest
{
    public const CURRENCIES = ['KES', 'TZS', 'UGX', 'RWF', 'BIF', 'ETB', 'NGN', 'ZAR', 'USD', 'EUR', 'GBP', 'INR', 'AED'];

    public const LANGUAGES = ['en', 'sw', 'fr'];

    public const DATE_FORMATS = ['d/m/Y', 'Y-m-d'];

    public const DATETIME_FORMATS = ['d/m/Y H:i', 'Y-m-d H:i:s'];

    public function authorize(): bool
    {
        return $this->user()?->hasPermission('A1.6', 'edit') ?? false;
    }

    public function rules(): array
    {
        return [
            // Password policy
            'security.password_min_length' => ['required', 'integer', 'min:6', 'max:64'],
            'security.password_require_uppercase' => ['boolean'],
            'security.password_require_lowercase' => ['boolean'],
            'security.password_require_number' => ['boolean'],
            'security.password_require_symbol' => ['boolean'],
            'security.password_expiry_days' => ['required', 'integer', 'min:0', 'max:365'],
            'security.password_history' => ['required', 'integer', 'min:0', 'max:24'],
            'security.password_check_breached' => ['boolean'],
            // Login & sessions
            'security.max_failed_attempts' => ['required', 'integer', 'min:1', 'max:20'],
            'security.lockout_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'security.session_idle_minutes' => ['required', 'integer', 'min:5', 'max:1440'],
            'security.session_absolute_minutes' => ['required', 'integer', 'min:60', 'max:43200'],
            'security.single_session' => ['boolean'],
            // Regional defaults
            'general.currency' => ['required', 'string', 'size:3', Rule::in(self::CURRENCIES)],
            'general.currency_symbol' => ['required', 'string', 'max:8'],
            'general.currency_decimals' => ['required', 'integer', 'min:0', 'max:4'],
            'general.language' => ['required', Rule::in(self::LANGUAGES)],
            'general.timezone' => ['required', Rule::in(DateTimeZone::listIdentifiers())],
            'general.date_format' => ['required', Rule::in(self::DATE_FORMATS)],
            'general.datetime_format' => ['required', Rule::in(self::DATETIME_FORMATS)],
            // Finance
            'finance.year_start' => ['required', 'date'],
            // Pharmacy — dispense flow mandate (per-dispense payment
            // stays optional under dispense_first; pay_first requires it).
            'pharmacy.dispense_flow' => ['required', Rule::in(['dispense_first', 'pay_first'])],
        ];
    }

    /** Cross-field sanity: the idle timeout may not exceed the absolute session. */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $idle = (int) $this->input('security.session_idle_minutes');
            $absolute = (int) $this->input('security.session_absolute_minutes');

            if ($idle > 0 && $absolute > 0 && $idle > $absolute) {
                $validator->errors()->add(
                    'security.session_idle_minutes',
                    'Idle timeout cannot exceed the absolute session limit.'
                );
            }
        });
    }
}
