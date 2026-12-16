<?php

$secret = env('REVERB_APP_SECRET');

return [
    'public_port' => (int) env('REVERB_PUBLIC_PORT', 8080),
    'apps' => [
        'provider' => 'config',
        // Package discovery can run before local setup. Never register an unsigned app.
        'apps' => ! is_string($secret) || trim($secret) === '' ? [] : [[
            'app_id' => 'tradeledger',
            'key' => 'tradeledger',
            'secret' => $secret,
            'allowed_origins' => ['localhost', '127.0.0.1'],
            'accept_client_events_from' => 'none',
            // Reverb resolves one signed session per socket when disconnecting it on logout.
            'max_channels_per_connection' => 1,
            'ping_interval' => 20,
            'activity_timeout' => 30,
            'max_message_size' => 4096,
        ]],
    ],
];
