<?php

return [
    'default' => env('BROADCAST_CONNECTION', 'null'),
    'connections' => [
        'reverb' => [
            'driver' => 'reverb',
            'app_id' => 'tradeledger',
            'key' => 'tradeledger',
            'secret' => env('REVERB_APP_SECRET'),
            'options' => [
                'host' => 'reverb',
                'port' => 8080,
                'scheme' => 'http',
                'useTLS' => false,
                // Pusher sets a per-request timeout, overriding Guzzle's default.
                'timeout' => 1,
            ],
            'client_options' => ['connect_timeout' => 0.5],
        ],
    ],
];
