<?php

namespace App\Services\Trades;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use JsonException;

final class TradeEventValidator
{
    // Bound the decoded PHP array's memory independently of Kafka's transport limits.
    private const int MAX_RECORD_BYTES = 65536;

    public static function oversized(?string $key, ?string $json): bool
    {
        return strlen($key ?? '') + strlen($json ?? '') > self::MAX_RECORD_BYTES;
    }

    public function parse(?string $key, ?string $json): TradeEvent
    {
        if (self::oversized($key, $json)) {
            throw new InvalidTradeEvent('Decoded trade exceeds the size limit');
        }

        $event = $this->decode($key, $json);
        if (strlen($event->comment ?? '') > TradeEvent::MAX_COMMENT_BYTES) {
            throw new InvalidTradeEvent('Comment exceeds the size limit');
        }

        return $event;
    }

    public function parseStoredClose(string $key, string $json): TradeEvent
    {
        // These are normalized A1 fields, already accepted under the limits in force at receipt.
        $event = $this->decode($key, $json);
        if ($event->type !== TradeEvent::CLOSED) {
            throw new InvalidTradeEvent('Expected a stored close');
        }

        return $event;
    }

    private function decode(?string $key, ?string $json): TradeEvent
    {
        try {
            $data = json_decode($json ?? '', true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new InvalidTradeEvent('Invalid JSON', previous: $error);
        }

        if (! is_array($data) || ! Str::isUuid($data['event_id'] ?? null)) {
            throw new InvalidTradeEvent('Expected an event_id UUID');
        }

        if ($this->memberCount($json) !== count($data)) {
            throw new InvalidTradeEvent('Duplicate top-level field');
        }

        $type = $data['event_type'] ?? null;
        if (! in_array($type, [TradeEvent::OPENED, TradeEvent::CLOSED, TradeEvent::ADJUSTED], true)) {
            throw new InvalidTradeEvent('Unknown event_type');
        }

        $login = $data['login'] ?? null;
        if (! is_int($login) || $login < 1 || $key !== (string) $login) {
            throw new InvalidTradeEvent('Message key must match a positive integer login');
        }

        $currency = $data['currency'] ?? null;
        if (! is_string($currency) || ! preg_match('/\A[A-Z]{3}\z/', $currency)) {
            throw new InvalidTradeEvent('Invalid currency');
        }

        $comment = $data['comment'] ?? null;
        if ($comment !== null && (! is_string($comment) || str_contains($comment, "\0"))) {
            throw new InvalidTradeEvent('Invalid comment');
        }

        $time = $this->timestamp($data['occurred_at'] ?? null);
        $profit = $this->decimal('profit', $data['profit'] ?? null);
        $positionId = $data['position_id'] ?? null;
        $symbol = $data['symbol'] ?? null;
        $side = $data['side'] ?? null;
        $volume = $data['volume'] ?? null;
        $price = $data['price'] ?? null;

        if ($type === TradeEvent::ADJUSTED) {
            if ($positionId !== null || $symbol !== null || $side !== null || $volume !== null || $price !== null) {
                throw new InvalidTradeEvent('Balance adjustments cannot contain position details');
            }
        } else {
            if (! is_int($positionId) || $positionId < 1) {
                throw new InvalidTradeEvent('Invalid position_id');
            }

            if (! is_string($symbol) || ! preg_match('/\A[A-Za-z0-9][A-Za-z0-9._+-]{0,31}\z/', $symbol)) {
                throw new InvalidTradeEvent('Invalid symbol');
            }

            if (! in_array($side, ['buy', 'sell'], true)) {
                throw new InvalidTradeEvent('Invalid side');
            }

            $volume = $this->decimal('volume', $volume);
            $price = $this->decimal('price', $price);
            if ($type === TradeEvent::OPENED && $profit !== '0.00000000') {
                throw new InvalidTradeEvent('Opening profit must be zero');
            }
        }

        return new TradeEvent(
            strtolower($data['event_id']), $type, $time, $login, $currency,
            $profit, $comment, $positionId, $symbol, $side, $volume, $price,
        );
    }

    // json_decode validates syntax but collapses repeated keys, including escaped equivalents.
    // Each top-level member in the original object has one colon outside strings and nested values.
    private function memberCount(string $json): int
    {
        $count = $depth = 0;
        $quoted = false;
        for ($i = 0, $length = strlen($json); $i < $length; $i++) {
            $char = $json[$i];
            if ($char === '"') {
                $quoted = ! $quoted;
            } elseif ($quoted) {
                if ($char === '\\') {
                    $i++;
                }
            } elseif ($char === '{' || $char === '[') {
                $depth++;
            } elseif ($char === '}' || $char === ']') {
                $depth--;
            } elseif ($char === ':' && $depth === 1) {
                $count++;
            }
        }

        return $count;
    }

    private function decimal(string $field, mixed $value): string
    {
        // Check the scale before PostgreSQL can round it. Never convert through a PHP float.
        if (! is_string($value) || ! preg_match('/\A(-?)([0-9]{1,16})(?:\.([0-9]{1,8}))?\z/', $value, $parts)) {
            throw new InvalidTradeEvent("Invalid decimal string for {$field}");
        }

        $integer = ltrim($parts[2], '0') ?: '0';
        $magnitude = $integer.'.'.str_pad($parts[3] ?? '', 8, '0');
        if ($field === 'volume' && strlen($integer) > 10) {
            throw new InvalidTradeEvent('Volume exceeds NUMERIC(18,8)');
        }

        if ($field !== 'profit' && ($parts[1] === '-' || $magnitude === '0.00000000')) {
            throw new InvalidTradeEvent("Expected positive {$field}");
        }

        return $magnitude === '0.00000000' ? $magnitude : $parts[1].$magnitude;
    }

    private function timestamp(mixed $value): CarbonImmutable
    {
        if (! is_string($value) ||
            ! preg_match('/\A(\d{4})-(\d{2})-(\d{2})T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)\z/', $value, $date) ||
            ! checkdate((int) $date[2], (int) $date[3], (int) $date[1])) {
            throw new InvalidTradeEvent('Expected occurred_at with a date, time and time zone');
        }

        $utc = CarbonImmutable::parse($value)->utc();
        if ($utc->year < 1 || $utc->year > 9999) {
            throw new InvalidTradeEvent('UTC timestamp is outside the supported year range');
        }

        return $utc;
    }
}
