<?php

namespace App\Services\Pricing;

use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class PositionQuotes
{
    public function __construct(private PricingClient $client) {}

    /** @param list<string> $symbols */
    public function forSymbols(array $symbols): object
    {
        if ($symbols === []) {
            return (object) [];
        }

        $symbols = array_values(array_unique($symbols));
        $start = hrtime(true);
        $failure = null;
        try {
            $quotes = $this->client->getQuotes($symbols);
        } catch (PricingException $error) {
            $quotes = $error->available;
            $failure = $error->reason;
        }

        $result = [];
        $available = 0;
        foreach ($symbols as $symbol) {
            $quote = $quotes->get($symbol);
            if ($quote === null) {
                $result[$symbol] = ['status' => 'unavailable'];

                continue;
            }

            $available++;
            $result[$symbol] = [
                'status' => 'available',
                'bid' => $quote->bid,
                'ask' => $quote->ask,
                'timestamp' => $quote->timestamp->toISOString(),
            ];
        }

        try {
            Log::log($failure === null ? 'debug' : 'warning', 'pricing.positions', [
                'requested' => count($symbols),
                'available' => $available,
                'unavailable' => count($symbols) - $available,
                'failure' => $failure?->name,
                'duration_ms' => intdiv(hrtime(true) - $start, 1_000_000),
            ]);
        } catch (Throwable) {
            error_log('Unable to write the pricing log.');
        }

        // A page containing only symbol "0" must also serialize as a JSON object.
        return (object) $result;
    }
}
