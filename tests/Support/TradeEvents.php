<?php

namespace Tests\Support;

use Illuminate\Support\Str;

final class TradeEvents
{
    public static function open(): array
    {
        return [
            'event_id' => (string) Str::uuid(),
            'event_type' => 'position.opened',
            'occurred_at' => '2026-11-30T09:15:02.123456Z',
            'login' => 5012345,
            'position_id' => 456,
            'symbol' => 'EURUSD',
            'side' => 'buy',
            'volume' => '1.50',
            'price' => '1.08432',
            'profit' => '0.00',
            'currency' => 'USD',
            'comment' => '<b>untrusted</b>',
        ];
    }

    public static function close(): array
    {
        return array_replace(self::open(), [
            'event_type' => 'position.closed',
            'occurred_at' => '2026-11-30T11:15:02.123457+02:00',
            'volume' => '1.50000000',
            'price' => '1.08401',
            'profit' => '-12.34000001',
            'comment' => 'Closed',
        ]);
    }

    public static function adjustment(string $amount): array
    {
        return [
            'event_id' => (string) Str::uuid(),
            'event_type' => 'balance.adjusted',
            'occurred_at' => '2026-11-30T09:15:02Z',
            'login' => 5012345,
            'currency' => 'USD',
            'profit' => $amount,
        ];
    }
}
