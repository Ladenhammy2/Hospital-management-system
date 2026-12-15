import { appBase } from './url';

/**
 * Thin fetch wrapper for REST endpoints (lab analyzers, integrations,
 * and any non-Inertia API calls). Inertia page visits use router instead.
 */
const BASE_URL = `${window.location.origin}${appBase()}/api`;

async function request(method, path, body, options = {}) {
    const response = await fetch(`${BASE_URL}${path}`, {
        method,
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            ...(body ? { 'Content-Type': 'application/json' } : {}),
            ...options.headers,
        },
        credentials: 'same-origin',
        body: body ? JSON.stringify(body) : undefined,
        ...options,
    });

    if (!response.ok) {
        const payload = await response.json().catch(() => ({}));
        const error = new Error(payload.message || `Request failed (${response.status})`);
        error.status = response.status;
        error.errors = payload.errors || {};
        throw error;
    }

    return response.status === 204 ? null : response.json();
}

export const api = {
    get: (path, options) => request('GET', path, null, options),
    post: (path, body, options) => request('POST', path, body, options),
    put: (path, body, options) => request('PUT', path, body, options),
    patch: (path, body, options) => request('PATCH', path, body, options),
    delete: (path, options) => request('DELETE', path, null, options),
};
