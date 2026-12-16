import Pusher from 'pusher-js';
import { api } from './api.js';

// One portal session, one active account. Only a signed subscription is live.
export function createFeed(key, port) {
    let client;
    let active;

    async function authorize({ socketId, channelName }, done) {
        const session = active;
        if (!session || session.name !== channelName) return done(new Error('Inactive channel'));
        try {
            const auth = await api('broadcasting/auth', {
                token: session.token, signal: session.signal,
                body: { socket_id: socketId, channel_name: channelName },
            });
            if (!session.signal.aborted && client.connection.socket_id === socketId) done(null, auth);
        } catch (error) {
            if (session.signal.aborted || client.connection.socket_id !== socketId) return;
            done(error);
            clearTimeout(session.retry);
            session.retry = setTimeout(() => {
                if (client.connection.state === 'connected') client.subscribe(channelName);
            }, error.retryAfter || 10000);
        }
    }

    return function subscribe({ accountId, token, signal, status, refresh }) {
        if (!window.WebSocket) return;
        client ??= new Pusher(key, {
            cluster: 'local', wsHost: location.hostname, wsPort: port, wssPort: port,
            forceTLS: location.protocol === 'https:', enabledTransports: ['ws'],
            enableStats: false, activityTimeout: 15000, pongTimeout: 5000,
            channelAuthorization: { customHandler: authorize },
        });
        const name = 'private-accounts.' + accountId;
        active = { name, token, signal };
        const down = ({ current }) => {
            if (current !== 'connected') status(false);
        };
        client.connection.bind('state_change', down);
        client.connect();
        const channel = client.subscribe(name);
        channel.bind('pusher:subscription_succeeded', () => status(true));
        channel.bind('pusher:subscription_error', () => status(false));
        channel.bind('App\\Events\\PositionUpdated', refresh);
        signal.addEventListener('abort', () => {
            clearTimeout(active.retry);
            active = null;
            channel.unbind_all();
            client.connection.unbind('state_change', down);
            // Disconnect first so the SDK cannot queue an unsubscribe on a closing socket.
            client.disconnect();
            client.unsubscribe(name);
        }, { once: true });
    };
}
