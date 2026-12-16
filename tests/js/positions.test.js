import assert from 'node:assert/strict';
import { test, afterEach } from 'node:test';
import { setImmediate } from 'node:timers/promises';
import { readFileSync } from 'node:fs';
import { JSDOM } from 'jsdom';
import { createFeed } from '../../resources/js/reverb.js';

const { window } = new JSDOM();
for (const name of ['document', 'HTMLElement', 'customElements', 'AbortController', 'AbortSignal', 'CustomEvent']) {
    globalThis[name] = window[name];
}
await import('../../resources/js/positions.js');
afterEach(() => document.body.replaceChildren());

const account = { data: { balance: '1234567890123456.12345678', currency: 'USD' } };
const hostile = '<img src=x onerror=alert(1)>';
const page = {
    data: [{
        symbol: 'EURUSD', position_id: 7, side: 'sell', volume: '1.50000000', open_price: '1.08432000',
        comment: hostile, profit: '-0.00000001',
    }],
    quotes: { EURUSD: { status: 'available', bid: '1.08430', ask: '1.08434', timestamp: '2026-11-30T09:15:02Z' } },
};
function mount(t, reply, subscribe) {
    t.mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    const requests = [];
    const streams = [];
    t.mock.method(globalThis, 'fetch', async (path, options) => {
        requests.push({ path, options });
        if (reply) return reply(path, options);
        return Response.json(path.includes('/positions') ? page : account);
    });
    const element = document.createElement('trade-positions');
    const select = (accountId, token = 'secret') => {
        element.session = { accountId, token, subscribe: subscribe ?? (stream => streams.push(stream)) };
    };
    select('1');
    document.body.append(element);
    const tick = async ms => {
        t.mock.timers.tick(ms);
        await setImmediate();
    };
    return { element, streams, requests, select, tick, find: selector => element.querySelector(selector) };
}

test('renders terminal text and exact values without interpreting markup', async t => {
    const { tick, find, element, requests } = mount(t);
    await tick(0);
    assert.equal(find('.comment').textContent, hostile);
    assert.equal(find('img'), null);
    assert.equal(find('.balance-amount strong').textContent, '1,234,567,890,123,456.12345678');
    assert.equal(find('td.loss').textContent, '-0.00000001');
    assert.equal(find('th.profit').textContent, 'Realised profit (USD)');
    assert.equal(find('td.profit').dataset.label, 'Realised profit (USD)');
    assert.match(element.textContent, /Unrealised profit and loss (is|are) unavailable/);
    assert.match(find('tbody').textContent, /1\.08430 \/ 1\.08434/);
    assert.ok(!element.outerHTML.includes('secret'));
    assert.equal(requests[1].options.headers.Authorization, 'Bearer secret');
});

test('standalone widget hides the table and paging controls during loading and on an empty first page', async t => {
    const reply = Promise.withResolvers();
    const { tick, find } = mount(t, path => path.includes('/positions') ? reply.promise : Response.json(account));
    await tick(0);
    assert.ok(find('table').hidden && find('nav').hidden);
    reply.resolve(Response.json({ data: [], quotes: {} }));
    await tick(0);
    assert.match(find('.notice').textContent, /No open positions/);
    assert.ok(find('table').hidden && find('nav').hidden);
});

test('standalone stylesheet preserves hidden controls and uses the same mobile profit label', () => {
    const css = readFileSync(new URL('../../resources/css/positions.css', import.meta.url), 'utf8');
    // jsdom cannot cascade nested media rules. Check the component contract without the portal CSS.
    assert.match(css, /trade-positions\s+\[hidden\]\s*\{\s*display:\s*none\s*!important/);
    assert.match(css, /td:nth-child\(7\)::before\s*\{\s*content:\s*attr\(data-label\)/);
});

test('an empty filtered second page never implies zero exposure, and manual refresh starts over', async t => {
    let closed = false;
    const { tick, streams, find, requests } = mount(t, path => {
        if (!path.includes('/positions')) return Response.json(account);
        if (path.includes('after=7')) return Response.json({ ...page, data: closed ? [] : [{ ...page.data[0], position_id: 8 }] });
        return Response.json({ ...page, next_after: closed ? undefined : '7' });
    });
    find('input').value = 'EURUSD';
    find('form').dispatchEvent(new window.Event('submit', { cancelable: true }));
    await tick(0);
    find('.next').click();
    await tick(1500);
    assert.equal(find('th small').textContent, '#8');
    closed = true;
    streams[0].refresh();
    await tick(1500);
    assert.equal(find('.notice').textContent, 'No open positions on this page.');
    assert.ok(!find('nav').hidden && !find('.prev').disabled);
    find('.refresh').click();
    await tick(1500);
    assert.equal(requests.at(-1).path, '/api/accounts/1/positions?include_quotes=1&symbol=EURUSD');
    assert.equal(find('th small').textContent, '#7');
    assert.ok(find('nav').hidden);
});

test('read backoff survives account changes and resets for a new sign-in', async t => {
    const { tick, requests, select, element } = mount(t, path => path.includes('/1')
        ? new Response('', { status: 429, headers: { 'Retry-After': '40' } })
        : Response.json(path.includes('/positions') ? page : account));
    await tick(0);
    select('2');
    await tick(39999);
    assert.equal(requests.length, 2);
    await tick(1);
    assert.equal(requests.length, 4);
    select('1');
    await tick(0);
    element.session = null;
    select('2', 'different');
    await tick(0);
    assert.equal(requests.length, 8);
    assert.equal(requests.at(-1).options.headers.Authorization, 'Bearer different');
});

test('channel and HTTP reads respect each other’s cooldown across account switches', async t => {
    globalThis.window = window;
    t.after(() => delete globalThis.window);
    class Client {
        connection = { state: 'connected', socket_id: '1.2', bind() {}, unbind() {} };
        constructor(key, options) { this.auth = options.channelAuthorization.customHandler; }
        connect() {}
        disconnect() {}
        unsubscribe() {}
        subscribe(channelName) {
            this.auth({ socketId: '1.2', channelName }, () => {});
            return { bind() {}, unbind_all() {} };
        }
    }
    let mode = 'auth';
    const { tick, select, requests, element } = mount(t, path => {
        const auth = path.endsWith('/broadcasting/auth');
        if (auth === (mode === 'auth')) return new Response('', { status: 429, headers: { 'Retry-After': '20' } });
        return Response.json(auth ? { auth: 'signed' } : path.includes('/positions') ? page : account);
    }, createFeed('key', 8080, Client));
    await tick(0);
    const initial = requests.length;
    assert.ok(requests.some(r => r.path.endsWith('/broadcasting/auth')));
    mode = 'reads';
    select('2');
    await tick(19999);
    assert.equal(requests.length, initial);
    await tick(1);
    assert.equal(requests.length, initial + 3);
    select('1');
    await tick(19999);
    assert.equal(requests.length, initial + 3);
    element.session = null;
    await tick(30000);
    assert.equal(requests.length, initial + 3);
});

test('polls until subscribed, coalesces live bursts, resyncs and tears down', async t => {
    const { tick, streams, requests, element, find } = mount(t);
    const stream = streams[0];
    await tick(0);
    assert.equal(requests.length, 2);
    await tick(5000);
    assert.equal(requests.length, 4);
    stream.status(true);
    await tick(1500);
    assert.equal(requests.length, 6);
    assert.equal(find('.connection').textContent, 'Live updates');
    await tick(5000);
    assert.equal(requests.length, 6);
    for (let i = 0; i < 500; i++) stream.refresh();
    await tick(0);
    assert.equal(requests.length, 8);
    stream.status(false);
    await tick(1500);
    await tick(5000);
    assert.equal(requests.length, 12);
    stream.status(true);
    await tick(1500);
    assert.equal(requests.length, 14);
    element.remove();
    assert.ok(stream.signal.aborted);
    stream.refresh();
    await tick(60000);
    assert.equal(requests.length, 14);
    assert.equal(element.textContent, '');
});

test('switching accounts during an outage polls only the new account until it reconnects', async t => {
    const { tick, streams, find, requests, select } = mount(t, path => {
        if (!path.includes('/positions')) return Response.json(account);
        return Response.json(path.includes('/1/') ? page : { data: [], quotes: {} });
    });
    streams[0].status(true);
    await tick(0);
    assert.ok(find('tbody tr'));
    streams[0].status(false);
    select('2');
    assert.ok(streams[0].signal.aborted);
    assert.equal(find('tbody tr'), null);
    await tick(0);
    // A late subscription acknowledgement from the old socket must not stop polling.
    streams[0].status(true);
    streams[0].refresh();
    assert.equal(find('.connection').textContent, 'Polling every 5s');
    await tick(5000);
    assert.equal(requests.length, 6);
    streams[1].status(true);
    await tick(1500);
    await tick(5000);
    assert.equal(requests.length, 8);
    assert.ok(requests.slice(2).every(r => r.path.startsWith('/api/accounts/2')));
    assert.equal(find('.connection').textContent, 'Live updates');
    assert.match(find('.notice').textContent, /No open/);
});

test('ignores a previous account response even if the transport misses cancellation', async t => {
    const wait = Promise.withResolvers();
    const { tick, streams, find, select } = mount(t, path => {
        if (path.includes('/1/positions')) return wait.promise;
        return Response.json(path.includes('/positions') ? { data: [], quotes: {} } : account);
    });
    await tick(0);
    select('2');
    assert.ok(streams[0].signal.aborted);
    await tick(0);
    wait.resolve(Response.json(page));
    await tick(0);
    assert.equal(find('tbody').children.length, 0);
    assert.match(find('.notice').textContent, /No open/);
});

for (const [first, second] of [[503, 401], [429, 403], [404, 503], [401, 403]]) {
    test('clears access on mixed read failures ' + first + ' then ' + second, async t => {
        const late = Promise.withResolvers();
        let failed = false;
        const { element, streams, tick, find, requests } = mount(t, path => {
            const positions = path.includes('/positions');
            if (!failed) return Response.json(positions ? page : account);
            return positions ? late.promise : new Response('', { status: first });
        });
        const lost = t.mock.fn();
        element.addEventListener('access-lost', lost);
        await tick(0);
        assert.ok(find('tbody tr'));
        failed = true;
        streams[0].refresh();
        await tick(1500);
        if (first === 401 || first === 404) assert.ok(streams[0].signal.aborted);
        late.resolve(new Response('', { status: second }));
        await tick(0);
        assert.equal(lost.mock.callCount(), 1);
        assert.ok(streams[0].signal.aborted);
        assert.equal(element.textContent, '');
        await tick(60000);
        assert.equal(requests.length, 4);
    });
}

for (const [first, second] of [[0, 30], [5, 30], [30, 5]]) {
    test('respects both read deadlines when refresh is queued (' + first + ', ' + second + ')', async t => {
        const late = Promise.withResolvers();
        const limited = seconds => new Response('', { status: 429, headers: { 'Retry-After': String(seconds) } });
        const { tick, streams, requests } = mount(t, path => {
            if (path.includes('/positions')) return late.promise;
            return first ? limited(first) : new Response('', { status: 503 });
        });
        await tick(0);
        streams[0].refresh();
        late.resolve(limited(second));
        await tick(0);
        await tick(29999);
        assert.equal(requests.length, 2);
        await tick(1);
        assert.equal(requests.length, 4);
    });
}

test('a late denial from a previous account cannot clear the new session', async t => {
    const late = Promise.withResolvers();
    const { tick, select, element, find, streams } = mount(t, path => {
        if (path.includes('/1/positions')) return late.promise;
        return Response.json(path.includes('/positions') ? page : account);
    });
    const lost = t.mock.fn();
    element.addEventListener('access-lost', lost);
    await tick(0);
    select('2');
    await tick(0);
    late.resolve(new Response('', { status: 401 }));
    await tick(0);
    assert.ok(find('tbody tr'));
    assert.ok(!streams[1].signal.aborted);
    assert.equal(lost.mock.callCount(), 0);
});

test('keeps large ticket and cursor values exact and resets pagination on filtering', async t => {
    const cursor = '9223372036854775806';
    const { tick, find, requests } = mount(t, path => {
        if (!path.includes('/positions')) return Response.json(account);
        return new Response(JSON.stringify({ ...page, next_after: cursor }).replace('"position_id":7', '"position_id":' + cursor));
    });
    await tick(0);
    assert.equal(find('th small').textContent, '#' + cursor);
    find('.next').click();
    await tick(1500);
    assert.ok(requests.at(-1).path.endsWith('&after=' + cursor));
    find('input').value = 'EUR+USD';
    find('form').dispatchEvent(new window.Event('submit', { cancelable: true }));
    await tick(1500);
    assert.equal(requests.at(-1).path, '/api/accounts/1/positions?include_quotes=1&symbol=EUR%2BUSD');
});

test('honours Retry-After even on a live update and clears data when access is revoked', async t => {
    let status = 200;
    const { tick, find, streams, element, requests } = mount(t, path => {
        if (status !== 200) return new Response('', { status, headers: { 'Retry-After': '12' } });
        return Response.json(path.includes('/positions') ? page : account);
    });
    let expired = false;
    element.addEventListener('access-lost', () => expired = true);
    await tick(0);
    status = 429;
    streams[0].refresh();
    await tick(1500);
    assert.match(find('.notice').textContent, /Retrying/);
    streams[0].refresh();
    await tick(11999);
    assert.equal(requests.length, 4);
    status = 401;
    await tick(1);
    assert.ok(expired && streams[0].signal.aborted);
    assert.equal(element.textContent, '');
});
