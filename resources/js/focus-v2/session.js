import { focusResponseError } from './errors.js';

// A Focus page can outlive the session's original CSRF token. Refresh only
// through the authenticated same-origin endpoint, never regenerate the token
// or replay an action after the active account has changed.
export function createFocusSession({ token = '', endpoint = '', viewerId, origin = globalThis.location?.origin, fetcher = (...args) => fetch(...args), onToken = () => {} } = {}) {
    let current = token;
    let pending = null;
    const validEndpoint = !!endpoint && !!origin && new URL(endpoint, origin).origin === origin;
    const checkAbort = signal => {
        if (signal?.aborted) throw new DOMException('Отменено', 'AbortError');
    };
    async function refresh(rejectedToken) {
        if (!validEndpoint || !viewerId) throw focusResponseError(419);
        if (rejectedToken !== undefined && current !== rejectedToken) return current;
        if (!pending) {
            pending = (async () => {
                const controller = new AbortController();
                const timeout = setTimeout(() => controller.abort(), 10000);
                try {
                    const response = await fetcher(endpoint, {
                        method: 'GET', credentials: 'same-origin', cache: 'no-store', redirect: 'error',
                        headers: { Accept: 'application/json' }, signal: controller.signal,
                    });
                    const data = await response.json().catch(() => null);
                    if (!response.ok) throw focusResponseError(response.status, data ?? {});
                    if (!data || Number(data.viewer_id) !== Number(viewerId)) throw focusResponseError(401);
                    if (typeof data.csrf_token !== 'string' || !data.csrf_token || data.csrf_token.length > 512) throw focusResponseError(419);
                    current = data.csrf_token;
                    onToken(current);
                    return current;
                } finally { clearTimeout(timeout); }
            })().finally(() => { pending = null; });
        }
        return pending;
    }
    async function request(url, options = {}) {
        const method = String(options.method || 'GET').toUpperCase();
        const write = !['GET', 'HEAD', 'OPTIONS'].includes(method);
        if (origin && new URL(url, origin).origin !== origin) throw focusResponseError(403);
        const send = value => {
            checkAbort(options.signal);
            return fetcher(url, { ...options, credentials: 'same-origin',
                headers: { ...options.headers, ...(write ? { 'X-CSRF-TOKEN': value } : {}) },
            });
        };
        const used = current;
        const response = await send(used);
        if (response.status !== 419 || !write || !validEndpoint || !viewerId) return response;
        await refresh(used);
        checkAbort(options.signal);
        // 419 is rejected by Laravel before the controller. Replay once only,
        // with exactly the same body, draft identity, upload ID and revision.
        return send(current);
    }
    return { get value() { return current; }, refresh, request };
}

export function focusSessionFetch(url, options, csrf) {
    if (csrf && typeof csrf.request === 'function') return csrf.request(url, options);
    return fetch(url, { ...options, headers: { ...options.headers, 'X-CSRF-TOKEN': csrf } });
}

export function focusCsrfValue(csrf) {
    return typeof csrf === 'string' ? csrf : csrf?.value ?? '';
}
