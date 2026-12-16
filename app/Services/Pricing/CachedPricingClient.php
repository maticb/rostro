<?php

namespace App\Services\Pricing;

use App\Support\DemoEnvironment;
use ErrorException;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Facades\Redis;
use RedisException;

final readonly class CachedPricingClient implements PricingClient
{
    private const int QUOTE_SECONDS = 5;

    private const int COOLDOWN_SECONDS = 1;

    private const int WAIT_MS = 2500;

    // One atomic check and reservation for the batch. Never wait while holding a lock.
    private const string RESERVE = <<<'LUA'
        local entries = {}
        for i, key in ipairs(KEYS) do
            -- MGET treats a non-string key as absent. NX protects it from replacement.
            local value = redis.call('MGET', key)[1]
            if not value then
                local reserved = redis.call('SET', key, ARGV[1], 'EX', ARGV[2], 'NX')
                value = reserved and ARGV[1] or 'invalid'
            end
            entries[i] = value
        end
        return entries
        LUA;

    // Each reservation has a primary key and a short-lived outcome for existing waiters.
    // Only the primary controls when another caller can try again.
    private const string PUBLISH = <<<'LUA'
        local owner, lease, quoteTTL, cooldown = ARGV[1], ARGV[2], ARGV[3], ARGV[4]
        for i = 1, #KEYS / 2 do
            local key, outcome = KEYS[2*i-1], KEYS[2*i]
            if redis.call('MGET', key)[1] == owner then
                local value = ARGV[4+i]
                if value == 'missing' or string.sub(value, 1, 8) == 'failure:' then
                    redis.call('SET', outcome, value, 'EX', lease)
                    redis.call('SET', key, value, 'EX', cooldown)
                else
                    redis.call('SET', key, value, 'EX', quoteTTL)
                end
            end
        end
        return 1
        LUA;

    public function __construct(private PricingClient $source) {}

    public function getQuotes(array $symbols): QuoteMap
    {
        $symbols = Quote::distinctSymbols($symbols);
        if ($symbols === []) {
            return new QuoteMap;
        }

        $keys = array_map(self::cacheKey(...), $symbols);
        $owner = 'loading:'.bin2hex(random_bytes(16));
        $leaseSeconds = max(5, config('pricing.timeout') + 3);
        $deadline = hrtime(true) + self::WAIT_MS * 1_000_000;

        try {
            $redis = Redis::connection('pricing');
            $entries = $redis->eval(self::RESERVE, count($keys), ...[...$keys, $owner, $leaseSeconds]);
            if (! is_array($entries) || count($entries) !== count($keys)) {
                throw new PricingException(PricingFailure::Cache);
            }

            $owned = [];
            foreach ($entries as $index => $entry) {
                if ($entry === $owner) {
                    $owned[$keys[$index]] = $symbols[$index];
                }
            }
            if ($owned !== []) {
                $this->refresh($redis, $owner, $owned, $leaseSeconds);
                $entries = $this->reread($redis, $keys, $entries);
            }

            // Re-read the whole batch so a hit expiring during a slow refresh is never served.
            while (array_any($entries, self::loading(...))) {
                $remaining = intdiv($deadline - hrtime(true), 1000);
                if ($remaining <= 0) {
                    break;
                }
                usleep(min($remaining, random_int(25_000, 50_000)));
                $entries = $this->reread($redis, $keys, $entries);
            }
        } catch (RedisException|ErrorException) {
            // Bypassing Redis on an outage would send every concurrent request to SOAP.
            throw new PricingException(PricingFailure::Cache);
        }

        return $this->decode($symbols, $entries);
    }

    public static function cacheKey(string $symbol): string
    {
        $endpoint = config('pricing.endpoint');
        if ($endpoint === null || $endpoint === '') {
            if (! DemoEnvironment::enabled()) {
                throw new PricingException(PricingFailure::Configuration);
            }
            $endpoint = '';
        } elseif (! is_string($endpoint)) {
            throw new PricingException(PricingFailure::Configuration);
        }

        $feed = hash('sha256', config('app.env')."\0".app()->environment()."\0".$endpoint);

        return 'pricing:v1:{'.$feed.'}:'.$symbol;
    }

    /**
     * @param  PhpRedisConnection  $redis
     * @param  array<string, string>  $owned  Redis key to exact symbol
     */
    private function refresh(Connection $redis, string $owner, array $owned, int $leaseSeconds): void
    {
        try {
            $quotes = $this->source->getQuotes(array_values($owned));
            $fallback = 'missing';
        } catch (PricingException $error) {
            $quotes = $error->available;
            $fallback = 'failure:'.$error->reason->value;
        }

        $keys = [];
        $arguments = [$owner, $leaseSeconds, self::QUOTE_SECONDS, self::COOLDOWN_SECONDS];
        foreach ($owned as $key => $symbol) {
            $keys[] = $key;
            $keys[] = $key.':outcome:'.$owner;
            $quote = $quotes->get($symbol);
            $arguments[] = $quote ? json_encode($quote, JSON_THROW_ON_ERROR) : $fallback;
        }

        if ($redis->eval(self::PUBLISH, count($keys), ...[...$keys, ...$arguments]) !== 1) {
            throw new PricingException(PricingFailure::Cache);
        }
    }

    private function reread(Connection $redis, array $keys, array $previous): array
    {
        // A peer can finish and its cooldown expire entirely during our SOAP call.
        // Read only the outcomes for leases we observed. A retry has a different key.
        $readKeys = $keys;
        $outcomeIndexes = [];
        foreach ($previous as $index => $entry) {
            if (self::loading($entry)) {
                $outcomeIndexes[$index] = count($readKeys);
                $readKeys[] = $keys[$index].':outcome:'.$entry;
            }
        }

        $values = $redis->mget($readKeys);
        $latest = array_slice($values, 0, count($keys));
        foreach ($latest as $index => $entry) {
            if ($entry !== null) {
                continue;
            }

            $observed = isset($outcomeIndexes[$index]) ? $values[$outcomeIndexes[$index]] : $previous[$index];

            // Only completed negative results survive a missing key, never a price.
            if ($observed === 'missing' || $observed === 'invalid' || str_starts_with($observed ?? '', 'failure:')) {
                $latest[$index] = $observed;
            }
        }

        return $latest;
    }

    private static function loading(?string $entry): bool
    {
        return $entry !== null && str_starts_with($entry, 'loading:');
    }

    private function decode(array $symbols, array $entries): QuoteMap
    {
        $quotes = [];
        $failure = null;
        foreach ($symbols as $index => $symbol) {
            $entry = $entries[$index];
            if ($entry === 'missing') {
                continue;
            }
            if ($entry === null || self::loading($entry)) {
                $failure ??= PricingFailure::Busy;

                continue;
            }
            if (str_starts_with($entry, 'failure:')) {
                $failure ??= PricingFailure::tryFrom(substr($entry, 8)) ?? PricingFailure::Cache;

                continue;
            }

            try {
                $quotes[] = $this->decodeQuote($symbol, $entry);
            } catch (PricingException $error) {
                $failure ??= $error->reason;
            }
        }

        $available = new QuoteMap(...$quotes);
        if ($failure !== null) {
            throw new PricingException($failure, $available);
        }

        return $available;
    }

    private function decodeQuote(string $symbol, string $entry): Quote
    {
        $data = json_decode($entry, true, depth: 4);
        if (($data['symbol'] ?? null) !== $symbol) {
            throw new PricingException(PricingFailure::Cache);
        }

        return Quote::fromValues($symbol, $data['bid'] ?? null, $data['ask'] ?? null, $data['timestamp'] ?? null);
    }
}
