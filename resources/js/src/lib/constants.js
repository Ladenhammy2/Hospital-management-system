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
