import { api } from './api.js';

// This template contains only literals. All API and user values enter text nodes.
const template = document.createElement('template');
template.innerHTML = `
    <section class="balance">
        <div class="balance-label">Account balance</div>
        <div class="balance-amount"><strong>—</strong> <span></span></div>
        <div class="connection" role="status">Connecting</div>
    </section>
    <section class="book">
        <div class="toolbar">
            <h1>Open positions <span class="count"></span></h1>
            <form role="search">
                <input type="search" aria-label="Exact symbol" placeholder="Filter by symbol" maxlength="32"
                       pattern="[A-Za-z0-9][A-Za-z0-9._+\\-]*" title="Enter one exact symbol">
                <button aria-label="Filter positions" title="Filter positions">
                    <svg viewBox="0 0 24 24"><circle cx="10" cy="10" r="6.5"/><path d="m15 15 6 6"/></svg>
                </button>
            </form>
            <button type="button" class="refresh" title="Refresh" aria-label="Refresh">
                <svg viewBox="0 0 24 24"><path d="M20 5v6h-6M4 19v-6h6M5 8a8 8 0 0 1 15 3M4 13a8 8 0 0 0 15 3"/></svg>
            </button>
        </div>
        <div class="notice" role="status">Loading positions…</div>
        <table hidden>
            <thead><tr>
                <th>Instrument</th><th>Side</th><th>Lots</th><th>Open price</th>
                <th>Bid / Ask</th><th>Comment</th><th class="profit">Realised profit</th>
            </tr></thead>
            <tbody></tbody>
        </table>
        <footer>
            <span class="updated"></span>
            <nav aria-label="Positions pages" hidden>
                <button class="prev">Previous</button><span></span><button class="next">Next</button>
            </nav>
        </footer>
    </section>
    <p class="footnote">Realised profit is recorded at close. Unrealised profit and loss are unavailable. Bid and ask prices are for display only.</p>
`;

function text(parent, tag, value, className = '') {
    const node = document.createElement(tag);
    node.textContent = value;
    node.className = className;
    parent.append(node);
    return node;
}

// Group and trim decimal strings without rounding or converting to binary floats.
function decimal(value) {
    const [whole, fraction = ''] = value.split('.');
    const digits = fraction.replace(/0+$/, '').padEnd(2, '0');
    return whole.replace(/\B(?=(\d{3})+(?!\d))/g, ',') + '.' + digits;
}

function positionRow(position, quotes, profitLabel) {
    const row = document.createElement('tr');
    const instrument = text(row, 'th', position.symbol);
    instrument.scope = 'row';
    text(instrument, 'small', '#' + position.position_id);
    const side = text(row, 'td', '');
    if (position.side === 'buy') text(side, 'span', 'Buy', 'buy');
    else if (position.side === 'sell') text(side, 'span', 'Sell', 'sell');
    else side.textContent = 'Unknown';
    text(row, 'td', decimal(position.volume));
    text(row, 'td', decimal(position.open_price));
    const quote = Object.hasOwn(quotes, position.symbol) && quotes[position.symbol];
    if (quote?.status === 'available') {
        const cell = text(row, 'td', quote.bid + ' / ' + quote.ask);
        text(cell, 'small', quote.timestamp.slice(0, 19).replace('T', ' ') + ' UTC');
    } else {
        text(row, 'td', 'Unavailable', 'muted');
    }
    text(row, 'td', position.comment_omitted ? 'Comment omitted' : position.comment || '—', 'comment');
    const color = position.profit.startsWith('-') ? 'loss' : /[1-9]/.test(position.profit) ? 'gain' : '';
    text(row, 'td', decimal(position.profit), 'profit ' + color).dataset.label = profitLabel;
    return row;
}

export class TradePositions extends HTMLElement {
    #session;
    #controller;
    #budget;

    set session(session) {
        // Account reads and channel authorisation share the user's quota across account changes.
        if (this.#session?.token !== session?.token) this.#budget = { retryAt: 0 };
        this.#session = session;
        if (this.isConnected) this.#mount();
    }

    disconnectedCallback() {
        this.#controller?.abort();
        this.replaceChildren();
    }

    connectedCallback() {
        this.#mount();
    }

    #mount() {
        this.disconnectedCallback();
        if (!this.#session) return;
        this.#controller = new AbortController();
        const { signal } = this.#controller;
        const { accountId, token, subscribe } = this.#session;
        const budget = this.#budget;
        if (!/^[1-9]\d{0,18}$/.test(accountId) || !token) throw new Error('Invalid account session');

        this.append(template.content.cloneNode(true));
        const find = (selector) => this.querySelector(selector);
        const account = 'accounts/' + accountId;
        const pages = [''];
        let symbol = '';
        let next;
        let timer;
        let live = false;
        let loading = false;
        let pending = false;
        let earliest = 0;
        let revision = 0;

        const refresh = () => {
            if (signal.aborted) return;
            clearTimeout(timer);
            if (loading) {
                pending = true;
                return;
            }
            timer = setTimeout(load, Math.max(0, Math.max(earliest, budget.retryAt) - Date.now()));
        };

        const setStatus = (connected) => {
            if (signal.aborted) return;
            live = connected;
            find('.connection').textContent = live ? 'Live updates' : 'Polling every 5s';
            find('.connection').classList.toggle('live', live);
            refresh();
        };

        // Either read can revoke access or extend the shared rate-limit deadline.
        const read = async path => {
            try {
                return await api(path, { token, signal, budget });
            } catch (error) {
                if (signal.aborted) throw error;
                if ([401, 403, 404].includes(error.status)) {
                    this.session = null;
                    this.dispatchEvent(new CustomEvent('access-lost'));
                }
                throw error;
            }
        };

        const load = async () => {
            // Authorisation may have extended the deadline since the timer was set.
            if (budget.retryAt > Date.now()) return refresh();
            const requested = revision;
            const params = new URLSearchParams({ include_quotes: '1' });
            if (symbol) params.set('symbol', symbol);
            if (pages.at(-1)) params.set('after', pages.at(-1));
            const notice = find('.notice');
            let failed = false;
            loading = true;
            pending = false;
            // Each snapshot costs two reads. Coalesce bursts into one trailing refresh.
            earliest = Date.now() + 1500;
            try {
                // Keep refreshes queued until both reads have reported their deadlines.
                const [details, positions] = await Promise.allSettled([
                    read(account),
                    read(account + '/positions?' + params),
                ]);
                if (signal.aborted || revision !== requested) return;
                if (details.status === 'rejected') throw details.reason;
                if (positions.status === 'rejected') throw positions.reason;
                const { data } = details.value;
                const page = positions.value;
                const profitLabel = 'Realised profit (' + data.currency + ')';
                const rows = page.data.map(position => positionRow(position, page.quotes, profitLabel));
                find('.balance-amount strong').textContent = decimal(data.balance);
                find('.balance-amount span').textContent = data.currency;
                find('th.profit').textContent = profitLabel;
                find('tbody').replaceChildren(...rows);
                find('table').hidden = !rows.length;
                find('.count').textContent = rows.length + (page.next_after ? '+' : '');
                const empty = symbol && pages.length === 1 ? 'No open positions for this symbol.' : 'No open positions on this page.';
                notice.textContent = rows.length ? '' : empty;
                find('.updated').textContent = 'Updated ' + new Date().toISOString().slice(11, 19) + ' UTC';
                next = page.next_after;
                find('nav').hidden = pages.length === 1 && !next;
                find('nav span').textContent = 'Page ' + pages.length;
                find('.prev').disabled = pages.length === 1;
                find('.next').disabled = !next;
            } catch {
                if (signal.aborted) return;
                failed = true;
                notice.textContent = 'Data may be out of date. Retrying automatically.';
            } finally {
                loading = false;
                if (!signal.aborted) {
                    if (pending) refresh();
                    else timer = setTimeout(refresh, live && !failed ? 30000 : 5000);
                }
            }
        };

        const navigate = () => {
            revision++;
            find('tbody').replaceChildren();
            find('table').hidden = find('nav').hidden = true;
            find('.count').textContent = '';
            find('.notice').textContent = 'Loading positions…';
            refresh();
        };
        const filter = () => {
            symbol = find('input').value;
            pages.length = 1;
            navigate();
        };
        find('form').addEventListener('submit', event => { event.preventDefault(); filter(); });
        find('input').addEventListener('input', event => { if (!event.target.value) filter(); });
        find('.next').addEventListener('click', () => { pages.push(next); navigate(); });
        find('.prev').addEventListener('click', () => { pages.pop(); navigate(); });
        find('.refresh').addEventListener('click', () => {
            if (pages.length === 1) return refresh();
            pages.length = 1;
            navigate();
        });
        signal.addEventListener('abort', () => clearTimeout(timer), { once: true });
        document.addEventListener('visibilitychange', () => {
            if (!document.hidden) refresh();
        }, { signal });

        setStatus(false);
        if (subscribe) subscribe({ accountId, token, signal, budget, status: setStatus, refresh });
    }
}
customElements.define('trade-positions', TradePositions);
