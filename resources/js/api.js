// Keep identifiers exact even when the API returns a PostgreSQL bigint as a JSON number.
function identifier(key, value, context) {
    if (['id', 'login', 'position_id'].includes(key) && typeof value === 'number') {
        if (context?.source) return context.source;
        if (!Number.isSafeInteger(value)) throw new Error('Unsupported identifier');
        return String(value);
    }
    return value;
}

export async function api(path, { token, body, signal, budget } = {}) {
    const timeout = AbortSignal.timeout(10000);
    const response = await fetch('/api/' + path, {
        method: body ? 'POST' : 'GET',
        credentials: 'omit',
        redirect: 'error',
        signal: signal ? AbortSignal.any([signal, timeout]) : timeout,
        headers: {
            Accept: 'application/json',
            ...(body && { 'Content-Type': 'application/json' }),
            ...(token && { Authorization: 'Bearer ' + token }),
        },
        body: body && JSON.stringify(body),
    });
    if (!response.ok) {
        const error = new Error('Request failed');
        error.status = response.status;
        error.retryAfter = Number(response.headers.get('Retry-After')) * 1000;
        if (budget && error.status === 429) {
            budget.retryAt = Math.max(budget.retryAt, Date.now() + (error.retryAfter || 60000));
        }
        throw error;
    }
    if (response.status !== 204) return JSON.parse(await response.text(), identifier);
}
