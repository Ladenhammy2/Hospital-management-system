/**
 * System-wide constants. Settings values come from the backend via
 * VITE_* env vars and the Inertia `settings` shared prop — every page
 * must use these defaults (see src/lib/formatters.js).
 */
export const APP_NAME = import.meta.env.VITE_APP_NAME || 'Clinic HMS';

export const SETTINGS = {
    currency: import.meta.env.VITE_APP_CURRENCY || 'KES',
    currencySymbol: import.meta.env.VITE_APP_CURRENCY_SYMBOL || 'KSh',
    decimalPrecision: Number(import.meta.env.VITE_APP_DECIMAL_PRECISION ?? 2),
    timezone: import.meta.env.VITE_APP_TIMEZONE || 'Africa/Nairobi',
    // PHP-style formats from env mapped by formatters.js
    dateFormat: import.meta.env.VITE_APP_DATE_FORMAT || 'd/m/Y',
    datetimeFormat: import.meta.env.VITE_APP_DATETIME_FORMAT || 'd/m/Y H:i',
};

/**
 * A1.6 — push the server-shared `settings` prop into SETTINGS so
 * formatters reflect admin-saved regional defaults live. Mutates the
 * object in place; all importers read it at call time.
 */
export function syncSharedSettings(shared) {
    if (!shared) return;
    if (shared.currency) SETTINGS.currency = shared.currency;
    if (shared.currency_symbol) SETTINGS.currencySymbol = shared.currency_symbol;
    if (shared.decimal_precision != null) SETTINGS.decimalPrecision = Number(shared.decimal_precision);
    if (shared.timezone) SETTINGS.timezone = shared.timezone;
    if (shared.date_format) SETTINGS.dateFormat = shared.date_format;
    if (shared.datetime_format) SETTINGS.datetimeFormat = shared.datetime_format;
}

export const GENDER_OPTIONS = [
    { value: 'male', label: 'Male' },
    { value: 'female', label: 'Female' },
    { value: 'other', label: 'Other' },
];

export const APPOINTMENT_STATUSES = [
    'scheduled',
    'checked_in',
    'in_consultation',
    'completed',
    'cancelled',
    'no_show',
];

export const USER_ROLES = [
    'admin',
    'doctor',
    'nurse',
    'receptionist',
    'lab_technician',
    'pharmacist',
    'accountant',
    'radiologist',
];

/**
 * Named tag colours (A4.14 colour_tag → patient banner, master list
 * badges). Fixed Tailwind classes so they survive the purge.
 */
export const TAG_COLOURS = {
    gray: 'bg-gray-400',
    blue: 'bg-blue-500',
    green: 'bg-emerald-500',
    amber: 'bg-amber-500',
    red: 'bg-red-500',
    purple: 'bg-purple-500',
};
