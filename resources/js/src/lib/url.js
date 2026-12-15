/**
 * Base-path-aware URL helper — the app is hosted under a subdirectory
 * (e.g. /clinic), so every internal href must go through url().
 * The base is derived from the Ziggy config injected by @routes,
 * which comes from APP_URL — no hardcoding.
 */
export function appBase() {
    // @routes injects `const Ziggy` (a lexical binding, not a window property).
    const config = typeof Ziggy !== 'undefined' ? Ziggy : window.Ziggy;
    const raw = config?.url || window.location.origin;
    return new URL(raw).pathname.replace(/\/$/, '');
}

/** url('patients') => '/clinic/patients'; url('/clinic/x') stays as-is. */
export function url(path = '') {
    const base = appBase();
    const clean = String(path).replace(/^\/+/, '');
    return `${base}/${clean}`;
}
