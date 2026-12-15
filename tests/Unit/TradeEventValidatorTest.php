<?php

namespace Tests\Unit;

use App\Services\Trades\InvalidTradeEvent;
use App\Services\Trades\TradeEventValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TradeEvents;

class TradeEventValidatorTest extends TestCase
{
    public function test_normalizes_decimal_strings_and_offsets_without_losing_precision(): void
    {
        $close = TradeEvents::close();
        $close['volume'] = '001.50';
        $close['price'] = '9999999999999999.99999999';
        $event = (new TradeEventValidator)->parse('5012345', json_encode($close));

        $this->assertSame('1.50000000', $event->volume);
        $this->assertSame('9999999999999999.99999999', $event->price);
        $this->assertSame('-12.34000001', $event->profit);
        $this->assertSame('2026-11-30T09:15:02.123457Z', $event->occurredAt->toISOString());
    }

    public static function badMessages(): iterable
    {
        yield 'tombstone' => [null];
        yield 'bad JSON' => ['{"login":'];
        yield 'list' => ['[]'];
        yield 'scalar' => ['false'];
        yield 'missing key' => [json_encode(TradeEvents::open()), null];
        yield 'wrong key' => [json_encode(TradeEvents::open()), '5012347'];
        yield 'adjustment with position' => [json_encode(TradeEvents::adjustment('1') + ['position_id' => 1])];
        foreach ([
            'bad UUID' => ['event_id' => 'abc'],
            'unknown event' => ['event_type' => 'position.deleted'],
            'string login' => ['login' => '5012345'],
            'zero id' => ['position_id' => 0],
            'decimal id' => ['position_id' => 1.5],
            'no currency' => ['currency' => null],
            'bad symbol' => ['symbol' => 'EUR USD'],
            'bad side' => ['side' => 'long'],
            'impossible date' => ['occurred_at' => '2026-02-29T00:00:00Z'],
            'UTC year below range' => ['occurred_at' => '0001-01-01T00:00:00+01:00'],
            'UTC year above range' => ['occurred_at' => '9999-12-31T23:59:59-01:00'],
            'no time zone' => ['occurred_at' => '2026-01-01T10:00:00'],
            'zero volume' => ['volume' => '0.000'],
            'volume overflow' => ['volume' => '10000000000'],
            'negative price' => ['price' => '-0.01'],
            'unexpected opening profit' => ['profit' => '0.01'],
            'extra scale' => ['price' => '1.000000001'],
            'too large' => ['price' => '10000000000000000'],
            'numeric amount' => ['profit' => 0],
            'numeric price' => ['price' => 1.501],
            'exponent' => ['price' => '1e4'],
            'non finite' => ['price' => 'NaN'],
            'binary comment' => ['comment' => "bad\0text"],
        ] as $case => $changes) {
            yield $case => [json_encode(array_replace(TradeEvents::open(), $changes))];
        }
    }

    #[DataProvider('badMessages')]
    public function test_rejects_malformed_or_invalid_messages(?string $json, ?string $key = '5012345'): void
    {
        $this->expectException(InvalidTradeEvent::class);
        (new TradeEventValidator)->parse($key, $json);
    }
}
