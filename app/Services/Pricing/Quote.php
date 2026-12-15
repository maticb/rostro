<?php

namespace App\Services\Pricing;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

final readonly class Quote
{
    public function __construct(
        public string $symbol,
        public string $bid,
        public string $ask,
        public CarbonImmutable $timestamp,
    ) {}

    /** @return list<string> */
    public static function distinctSymbols(array $symbols): array
    {
        foreach ($symbols as $symbol) {
            if (! self::validSymbol($symbol)) {
                throw new PricingException(PricingFailure::InvalidSymbol);
            }
        }

        return array_values(array_unique($symbols));
    }

    // Apply the same decimal and timestamp checks to SOAP fields and cached JSON.
    public static function fromValues(string $symbol, mixed $bid, mixed $ask, mixed $timestamp): self
    {
        if (! self::validSymbol($symbol) || ! self::validPrice($bid) || ! self::validPrice($ask)
            || BigDecimal::of($bid)->isGreaterThan($ask) || ! is_string($timestamp)) {
            throw new PricingException(PricingFailure::InvalidResponse);
        }

        return new self($symbol, $bid, $ask, self::timestamp($timestamp));
    }

    private static function validSymbol(mixed $symbol): bool
    {
        return is_string($symbol) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._+-]{0,31}\z/', $symbol) === 1;
    }

    private static function validPrice(mixed $price): bool
    {
        return is_string($price) && preg_match('/\A[0-9]{1,16}(?:\.[0-9]{1,8})?\z/', $price)
            && BigDecimal::of($price)->isPositive();
    }

    private static function timestamp(string $value): CarbonImmutable
    {
        if (! preg_match('/\A(\d{4})-(\d{2})-(\d{2})T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)\z/', $value, $date)
            || ! checkdate((int) $date[2], (int) $date[3], (int) $date[1])) {
            throw new PricingException(PricingFailure::InvalidResponse);
        }

        $utc = CarbonImmutable::parse($value)->utc();
        if ($utc->year < 1 || $utc->year > 9999) {
            throw new PricingException(PricingFailure::InvalidResponse);
        }

        return $utc;
    }
}
