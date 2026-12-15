<?php

namespace App\Services\Pricing;

use Carbon\CarbonImmutable;

final readonly class Quote
{
    public function __construct(
        public string $symbol,
        public string $bid,
        public string $ask,
        public CarbonImmutable $timestamp,
    ) {}

    public static function validSymbol(mixed $symbol): bool
    {
        return is_string($symbol) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._+-]{0,31}\z/', $symbol) === 1;
    }
}
