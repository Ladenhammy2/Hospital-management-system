import { SETTINGS } from './constants';

/**
 * Shared formatters — ALL pages must use these so currency, decimal
 * precision, timezone and date formats stay consistent system-wide.
 * Values default from `config/clinic.php` → .env → VITE_* vars.
 */

// PHP date format → date-fns/Intl compatible mapping
const PHP_TO_JS_TOKENS = {
    'd/m/Y': 'dd/MM/yyyy',
    'd/m/Y H:i': 'dd/MM/yyyy HH:mm',
    'Y-m-d': 'yyyy-MM-dd',
    'Y-m-d H:i:s': 'yyyy-MM-dd HH:mm:ss',
    'H:i': 'HH:mm',
};

const numberFormatter = (opts = {}) =>
    new Intl.NumberFormat(undefined, {
        minimumFractionDigits: SETTINGS.decimalPrecision,
        maximumFractionDigits: SETTINGS.decimalPrecision,
        ...opts,
    });

/** Format an amount using the default currency & decimal precision. */
export function formatCurrency(amount, { symbol = SETTINGS.currencySymbol } = {}) {
    const value = Number(amount ?? 0);
    return `${symbol} ${numberFormatter().format(value)}`;
}

/** Format a plain number using the default decimal precision. */
export function formatNumber(value) {
    return numberFormatter().format(Number(value ?? 0));
}

/** Format a date using the default date format + timezone. */
export function formatDate(value, format = SETTINGS.dateFormat) {
    return formatDateTime(value, format);
}

/** Format a datetime using the default datetime format + timezone. */
export function formatDateTime(value, format = SETTINGS.datetimeFormat) {
    if (!value) return '—';
    const date = value instanceof Date ? value : new Date(value);
    if (Number.isNaN(date.getTime())) return '—';

    const tokenFormat = PHP_TO_JS_TOKENS[format] || format;

    // Intl picks part order from the locale — assemble parts ourselves
    // so the CONFIGURED order (dd/MM vs MM/dd) is always honoured.
    const parts = Object.fromEntries(
        new Intl.DateTimeFormat('en-GB', {
            timeZone: SETTINGS.timezone,
            day: '2-digit', month: '2-digit', year: 'numeric',
            hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false,
        }).formatToParts(date).map((p) => [p.type, p.value])
    );

    switch (tokenFormat) {
        case 'dd/MM/yyyy':
            return `${parts.day}/${parts.month}/${parts.year}`;
        case 'dd/MM/yyyy HH:mm':
            return `${parts.day}/${parts.month}/${parts.year} ${parts.hour}:${parts.minute}`;
        case 'yyyy-MM-dd':
            return `${parts.year}-${parts.month}-${parts.day}`;
        case 'yyyy-MM-dd HH:mm:ss':
            return `${parts.year}-${parts.month}-${parts.day} ${parts.hour}:${parts.minute}:${parts.second}`;
        case 'HH:mm':
            return `${parts.hour}:${parts.minute}`;
        default:
            return new Intl.DateTimeFormat(undefined, {
                timeZone: SETTINGS.timezone,
                ...(buildIntlOptions(tokenFormat)),
            }).format(date);
    }
}

/** Format a time using the default time format + timezone. */
export function formatTime(value) {
    if (!value) return '—';
    const date = value instanceof Date ? value : new Date(value);
    if (Number.isNaN(date.getTime())) return '—';
    return new Intl.DateTimeFormat(undefined, {
        timeZone: SETTINGS.timezone,
        hour: '2-digit',
        minute: '2-digit',
        hour12: false,
    }).format(date);
}

/** Age in years from a date of birth. */
export function formatAge(dob) {
    if (!dob) return '—';
    const birth = new Date(dob);
    const now = new Date();
    let age = now.getFullYear() - birth.getFullYear();
    const m = now.getMonth() - birth.getMonth();
    if (m < 0 || (m === 0 && now.getDate() < birth.getDate())) age--;
    return `${age} yrs`;
}

function buildIntlOptions(format) {
    // Minimal mapping covering the token formats above
    switch (format) {
        case 'dd/MM/yyyy':
            return { day: '2-digit', month: '2-digit', year: 'numeric' };
        case 'dd/MM/yyyy HH:mm':
            return {
                day: '2-digit', month: '2-digit', year: 'numeric',
                hour: '2-digit', minute: '2-digit', hour12: false,
            };
        case 'yyyy-MM-dd':
            return { year: 'numeric', month: '2-digit', day: '2-digit' };
        case 'yyyy-MM-dd HH:mm:ss':
            return {
                year: 'numeric', month: '2-digit', day: '2-digit',
                hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false,
            };
        case 'HH:mm':
            return { hour: '2-digit', minute: '2-digit', hour12: false };
        default:
            return { dateStyle: 'medium', timeStyle: 'short' };
    }
}
