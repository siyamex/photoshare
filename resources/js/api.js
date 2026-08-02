/**
 * Thin fetch wrapper.
 *
 * Auth rides on the httpOnly cookies the server set at login, so no token ever
 * touches localStorage. When the 15-minute access token expires, the first 401
 * transparently triggers one refresh and one retry; concurrent callers share
 * that single refresh instead of stampeding the endpoint.
 */

let refreshPromise = null;

function apiBase() {
    return document.body?.dataset.apiBase || '/api';
}

/** Double-submit CSRF: echo the XSRF-TOKEN cookie back as a header. */
function csrfToken() {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : null;
}

function csrfHeaders(method) {
    if (['GET', 'HEAD', 'OPTIONS'].includes((method || 'GET').toUpperCase())) return {};

    const token = csrfToken();

    return token ? { 'X-XSRF-TOKEN': token } : {};
}

async function refreshSession() {
    if (refreshPromise) return refreshPromise;

    refreshPromise = fetch(`${apiBase()}/auth/refresh`, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
    })
        .then((response) => response.ok)
        .catch(() => false)
        .finally(() => {
            // Cleared on the next tick so callers awaiting this promise all
            // see the same result before a new refresh can start.
            setTimeout(() => {
                refreshPromise = null;
            }, 0);
        });

    return refreshPromise;
}

export class ApiError extends Error {
    constructor(message, status, errors) {
        super(message);
        this.name = 'ApiError';
        this.status = status;
        this.errors = errors || {};
    }
}

async function parse(response) {
    if (response.status === 204) return null;

    const text = await response.text();
    if (!text) return null;

    try {
        return JSON.parse(text);
    } catch {
        throw new ApiError('The server returned a malformed response.', response.status);
    }
}

/**
 * @param {string} path      path relative to /api
 * @param {object} options   fetch options; `json` is serialised for you
 * @param {boolean} allowRetry internal — prevents an infinite refresh loop
 */
export async function api(path, options = {}, allowRetry = true) {
    const { json, headers = {}, ...rest } = options;

    const init = {
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            ...csrfHeaders(rest.method || 'GET'),
            ...headers,
        },
        ...rest,
    };

    if (json !== undefined) {
        init.headers['Content-Type'] = 'application/json';
        init.body = JSON.stringify(json);
    }

    const response = await fetch(`${apiBase()}${path}`, init);

    if (response.status === 401 && allowRetry) {
        const refreshed = await refreshSession();

        if (refreshed) return api(path, options, false);

        // The refresh token is gone too — send the user back to sign in.
        window.location.href = `${document.body.dataset.appUrl || ''}/login`;
        throw new ApiError('Session expired.', 401);
    }

    const payload = await parse(response);

    if (!response.ok) {
        throw new ApiError(
            payload?.message || `Request failed with status ${response.status}.`,
            response.status,
            payload?.errors,
        );
    }

    return payload;
}

export const get = (path) => api(path);
export const post = (path, json) => api(path, { method: 'POST', json });
export const patch = (path, json) => api(path, { method: 'PATCH', json });
export const del = (path) => api(path, { method: 'DELETE' });

/** Raw request used by the uploader to PUT binary chunk bodies. */
export async function putBinary(path, body, { signal, contentType } = {}) {
    const response = await fetch(`${apiBase()}${path}`, {
        method: 'PUT',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'Content-Type': contentType || 'application/octet-stream',
            ...csrfHeaders('PUT'),
        },
        body,
        signal,
    });

    if (response.status === 401) {
        const refreshed = await refreshSession();

        if (refreshed) {
            return putBinary(path, body, { signal, contentType });
        }
    }

    const payload = await parse(response);

    if (!response.ok) {
        throw new ApiError(
            payload?.message || `Chunk upload failed with status ${response.status}.`,
            response.status,
            payload?.errors,
        );
    }

    return payload;
}

/** Multipart POST (avatar upload) — browser sets the boundary itself. */
export async function postForm(path, formData) {
    const response = await fetch(`${apiBase()}${path}`, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            ...csrfHeaders('POST'),
        },
        body: formData,
    });

    const payload = await parse(response);

    if (!response.ok) {
        throw new ApiError(
            payload?.message || `Upload failed with status ${response.status}.`,
            response.status,
            payload?.errors,
        );
    }

    return payload;
}

export { refreshSession };
