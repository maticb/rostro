import { api } from './api.js';
import { createFeed } from './reverb.js';
import './positions.js';

const login = document.querySelector('#login');
const form = login.querySelector('form');
const submit = form.querySelector('[type=submit]');
const email = form.querySelector('#email');
const password = form.querySelector('#password');
const reveal = form.querySelector('#reveal');
const alert = form.querySelector('[role=alert]');
const workspace = document.querySelector('#workspace');
const positions = workspace.querySelector('trade-positions');
const session = document.querySelector('#session');
const accounts = session.querySelector('select');
const profiles = form.querySelectorAll('[data-user]');
const subscribe = createFeed(document.body.dataset.key, Number(document.body.dataset.port));
let token;

function showPassword(show) {
    password.type = show ? 'text' : 'password';
    reveal.setAttribute('aria-pressed', String(show));
}

reveal.addEventListener('click', () => showPassword(password.type === 'password'));
for (const profile of profiles) {
    profile.addEventListener('click', () => {
        for (const other of profiles) other.setAttribute('aria-pressed', String(other === profile));
        email.value = profile.dataset.user + '@example.test';
        password.value = password.defaultValue;
        showPassword(false);
        alert.textContent = '';
        submit.focus();
    });
}
form.addEventListener('input', () => {
    for (const profile of profiles) profile.setAttribute('aria-pressed', 'false');
});

function selectAccount() {
    positions.session = accounts.value ? { accountId: accounts.value, token, subscribe } : null;
    workspace.querySelector('.footnote').textContent = accounts.value
        ? 'Profit is reported by the trading terminal. Bid and ask prices are for display only.'
        : 'No trading accounts are linked to this profile.';
}

accounts.addEventListener('change', selectAccount);
submit.disabled = false;
form.addEventListener('submit', async event => {
    event.preventDefault();
    if (submit.disabled) return;
    submit.disabled = true;
    alert.textContent = '';
    try {
        const { data } = await api('login', { body: { email: email.value, password: password.value } });
        password.value = '';
        showPassword(false);
        accounts.replaceChildren(...data.accounts.map(({ login, id }) => new Option(login, id)));
        token = data.token;
        login.hidden = true;
        workspace.hidden = session.hidden = false;
        selectAccount();
        accounts.focus();
    } catch (error) {
        alert.textContent = error.status === 429 ? 'Too many attempts. Try again in ' + error.retryAfter / 1000 + ' seconds.'
            : [401, 422].includes(error.status) ? 'Check your email address and password.'
                : 'Unable to sign in. Please try again.';
    } finally {
        submit.disabled = false;
    }
});

async function signOut(message = '') {
    const current = token;
    token = null;
    positions.session = null;
    session.hidden = workspace.hidden = true;
    accounts.replaceChildren();
    login.hidden = false;
    alert.textContent = message;
    for (const profile of profiles) profile.setAttribute('aria-pressed', 'false');
    password.focus();
    try {
        await api('logout', { token: current, body: {} });
    } catch (error) {
        if (!token && error.status !== 401) alert.textContent = 'Signed out locally. The server could not confirm token revocation.';
    }
}

document.querySelector('#logout').addEventListener('click', () => signOut());
positions.addEventListener('access-lost', () => signOut('Access expired. Please sign in again.'));
