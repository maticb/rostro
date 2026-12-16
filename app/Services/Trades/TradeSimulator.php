<?php

namespace App\Services\Trades;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Support\Str;

final class TradeSimulator
{
    public const array ACCOUNTS = [
        5012345 => ['currency' => 'USD', 'email' => 'alice@example.test'],
        5012346 => ['currency' => 'EUR', 'email' => 'alice@example.test'],
        5012347 => ['currency' => 'USD', 'email' => 'bob@example.test'],
    ];

    /**
     * Each batch of 20 contains nine pairs, one duplicate and one rotating scenario.
     *
     * @return Generator<int, array{string, string, string}> Login key, wire payload and scenario.
     */
    public function messages(int $count): Generator
    {
        $logins = array_keys(self::ACCOUNTS);
        $ticket = random_int(1_000_000_000_000, 8_000_000_000_000_000);
        $now = CarbonImmutable::now('UTC');

        for ($batch = 0; $count > 0; $batch++) {
            for ($pair = 0; $pair < 9 && $count > 0; $pair++) {
                $login = $logins[($batch + $pair) % count($logins)];
                [$open, $close] = $this->position($login, $ticket++, $now);
                if ($count === 1) {
                    // A short final batch can leave an open position, never an orphan close.
                    yield $this->record($open);

                    return;
                }

                if ($pair === 1) {
                    yield $this->record($close, 'early');
                    yield $this->record($open);
                } else {
                    yield $this->record($open);
                    yield $this->record($close);
                }
                $count -= 2;

                if ($pair !== 0 || $count === 0) {
                    continue;
                }

                yield $this->record($close, 'duplicate');
                $count--;
                if ($count === 0) {
                    return;
                }

                yield match ($batch % 5) {
                    0 => [(string) $login, '{"event_id":', 'malformed'],
                    1 => $this->record($this->adjustment($login, $now, '100.00', 'Deposit')),
                    3 => $this->record($this->adjustment($login, $now, '-2.50', 'Account fee')),
                    default => $this->record($this->position($login, $ticket++, $now)[0]),
                };
                $count--;
            }
        }
    }

    private function record(TradeEvent $event, ?string $scenario = null): array
    {
        return [(string) $event->login, $event->toJson(), $scenario ?? $event->type];
    }

    private function adjustment(int $login, CarbonImmutable $now, string $amount, string $comment): TradeEvent
    {
        return new TradeEvent(
            (string) Str::uuid(), TradeEvent::ADJUSTED, $now, $login, self::ACCOUNTS[$login]['currency'], $amount, $comment,
        );
    }

    /** @return array{TradeEvent, TradeEvent} */
    private function position(int $login, int $ticket, CarbonImmutable $now): array
    {
        $currency = self::ACCOUNTS[$login]['currency'];
        // Both contracts quote in USD. Use EURUSD on EUR accounts for a known conversion rate.
        $gold = $currency === 'USD' && random_int(0, 1) === 1;
        [$symbol, $anchor, $scale, $contract] = $gold
            ? ['XAUUSD', '2651.55', 2, 100]
            : ['EURUSD', '1.08432', 5, 100_000];
        $side = random_int(0, 1) ? 'buy' : 'sell';
        $volume = BigDecimal::ofUnscaledValue(random_int(1, 50), 2);
        $entry = BigDecimal::of($anchor)->plus(BigDecimal::ofUnscaledValue(random_int(-150, 150), $scale));
        $move = BigDecimal::ofUnscaledValue(random_int(-80, 80), $scale);
        $exit = $entry->plus($move);
        $profit = $move->multipliedBy($side === 'buy' ? $contract : -$contract)->multipliedBy($volume);
        if ($currency === 'EUR') {
            $profit = $profit->dividedBy($exit, 2, RoundingMode::HalfUp);
        }
        $opened = $now->subMinutes(random_int(5, 120));
        $closed = $opened->addSeconds(random_int(30, 299));

        return [
            new TradeEvent(
                (string) Str::uuid(), TradeEvent::OPENED, $opened, $login, $currency,
                '0.00', 'Market entry', $ticket, $symbol, $side, (string) $volume, (string) $entry,
            ),
            new TradeEvent(
                (string) Str::uuid(), TradeEvent::CLOSED, $closed, $login, $currency,
                (string) $profit->toScale(2), 'Market exit', $ticket, $symbol, $side, (string) $volume, (string) $exit,
            ),
        ];
    }
}
