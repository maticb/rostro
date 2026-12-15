<?php

return [
    'brokers' => env('KAFKA_BROKERS', 'kafka:9092'),
    'trades' => 'mt5.trade-events',
    'dead_letters' => 'mt5.trade-events.dlq',
    'group' => 'trade-ledger',
];
