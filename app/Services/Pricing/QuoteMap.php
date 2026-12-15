<?php

namespace App\Services\Pricing;

use Countable;
use Generator;
use IteratorAggregate;
use JsonSerializable;

/** @implements IteratorAggregate<string, Quote> */
final readonly class QuoteMap implements Countable, IteratorAggregate, JsonSerializable
{
    /** @var array<array-key, Quote> */
    private array $quotes;

    public function __construct(Quote ...$quotes)
    {
        $bySymbol = [];
        foreach ($quotes as $quote) {
            if (isset($bySymbol[$quote->symbol])) {
                throw new PricingException(PricingFailure::InvalidResponse);
            }
            $bySymbol[$quote->symbol] = $quote;
        }
        $this->quotes = $bySymbol;
    }

    public function get(string $symbol): ?Quote
    {
        return $this->quotes[$symbol] ?? null;
    }

    /** @param array<int, string> $symbols */
    public function only(array $symbols): self
    {
        $matches = array_intersect_key($this->quotes, array_flip($symbols));

        return new self(...array_values($matches));
    }

    public function count(): int
    {
        return count($this->quotes);
    }

    public function getIterator(): Generator
    {
        // PHP arrays convert keys such as "0" to integers. The DTO retains the exact symbol.
        foreach ($this->quotes as $quote) {
            yield $quote->symbol => $quote;
        }
    }

    public function jsonSerialize(): object
    {
        return (object) $this->quotes;
    }
}
