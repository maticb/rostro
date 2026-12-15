<?php

namespace Tests\Feature;

use App\Services\Pricing\CachedPricingClient;
use App\Services\Pricing\PricingClient;
use App\Services\Pricing\PricingException;
use App\Services\Pricing\PricingFailure;
use App\Services\Pricing\Quote;
use GuzzleHttp\Exception\NetworkTimeoutException;
use Illuminate\Http\Client\Request;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\Events\CommandExecuted;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\DataProvider;
use RedisException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class CachedPricingClientTest extends TestCase
{
    private string $feedId;

    private Connection $redis;

    private PricingClient $client;

    private string $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->feedId = bin2hex(random_bytes(8));
        config(['pricing.endpoint' => "https://{$this->feedId}.example.test/soap", 'pricing.timeout' => 2]);
        $this->redis = Redis::connection('pricing');
        $this->client = app(PricingClient::class);
        $this->fixture = file_get_contents(resource_path('fixtures/pricing/get-quotes-success.xml'));

        $keys = array_map(CachedPricingClient::cacheKey(...), ['EURUSD', 'XAUUSD', 'GBPUSD', '0', '000123']);
        // Outcome keys are specific to random leases and expire with them.
        $this->beforeApplicationDestroyed(fn () => $this->redis->del(...$keys));
    }

    public function test_overlap_fetches_only_uncached_symbols_and_hits_do_not_extend_the_five_second_ttl(): void
    {
        $batches = [];
        Http::fake(function (Request $request) use (&$batches) {
            preg_match_all('~<px:Symbol>([^<]+)</px:Symbol>~', $request->body(), $matches);
            $batches[] = $matches[1];

            return Http::response($this->fixture);
        });

        $first = $this->client->getQuotes(['EURUSD', 'EURUSD']);
        $this->assertCount(1, $first);
        $key = CachedPricingClient::cacheKey('EURUSD');
        $ttl = $this->redis->pttl($key);
        $this->assertGreaterThan(4000, $ttl);
        $this->assertLessThanOrEqual(5000, $ttl);
        usleep(50_000);

        $mixed = app(PricingClient::class)->getQuotes(['EURUSD', 'XAUUSD', 'GBPUSD']);
        $this->assertLessThan($ttl, $this->redis->pttl($key));
        $this->assertSame('1.08430', $mixed->get('EURUSD')->bid);
        $this->assertSame('2651.20', $mixed->get('XAUUSD')->bid);
        $this->assertSame('2026-11-30T09:15:02.000000Z', $mixed->get('EURUSD')->timestamp->toISOString());
        $this->assertNull($mixed->get('GBPUSD'));
        $this->assertCount(0, $this->client->getQuotes(['GBPUSD']));
        $this->assertCount(2, $this->client->getQuotes(['EURUSD', 'XAUUSD']));
        $this->assertSame([['EURUSD'], ['XAUUSD', 'GBPUSD']], $batches);

        // Expire one symbol only. Its neighbour must still be a hit.
        $this->redis->pexpire($key, 1);
        usleep(10_000);
        $this->client->getQuotes(['XAUUSD', 'EURUSD']);
        $this->assertSame(['EURUSD'], $batches[2]);
    }

    public function test_numeric_symbols_survive_redis_round_trip_with_precise_quotes(): void
    {
        $xml = str_replace(['EURUSD', 'XAUUSD', '1.08430', '1.08434', '02Z'],
            ['0', '000123', '9999999999999999.99999998', '9999999999999999.99999999', '02.123456Z'], $this->fixture);
        Http::fake([config('pricing.endpoint') => Http::response($xml)]);
        $first = $this->client->getQuotes(['0', '000123']);
        $hit = $this->client->getQuotes(['0', '000123']);
        $this->assertSame(json_encode($first), json_encode($hit));
        $this->assertSame('9999999999999999.99999998', $hit->get('0')->bid);
        $this->assertSame('000123', $hit->get('000123')->symbol);
        $this->assertSame('2026-11-30T09:15:02.123456Z', $hit->get('0')->timestamp->toISOString());
        Http::assertSentCount(1);
    }

    public function test_faults_have_a_short_cooldown_and_preserve_unaffected_quotes(): void
    {
        Http::fake([config('pricing.endpoint') => Http::sequence()
            ->push($this->fixture)
            ->push(file_get_contents(resource_path('fixtures/pricing/get-quotes-fault.xml')), 500)
            ->push($this->fixture)]);

        $this->client->getQuotes(['EURUSD', 'GBPUSD']);
        $this->assertFailure(PricingFailure::SoapFault, ['XAUUSD']);
        foreach (['XAUUSD', 'GBPUSD'] as $symbol) {
            $ttl = $this->redis->pttl(CachedPricingClient::cacheKey($symbol));
            $this->assertGreaterThan(0, $ttl);
            $this->assertLessThanOrEqual(1000, $ttl);
        }
        $failure = $this->assertFailure(PricingFailure::SoapFault, ['EURUSD', 'XAUUSD']);
        $this->assertSame('1.08430', $failure->available->get('EURUSD')->bid);
        $this->assertNull($failure->available->get('XAUUSD'));
        Http::assertSentCount(2);

        usleep(1_100_000);
        $this->assertCount(2, $this->client->getQuotes(['EURUSD', 'XAUUSD', 'GBPUSD']));
        Http::assertSentCount(3);
    }

    public function test_a_timeout_is_shared_without_retrying_and_the_lease_outlasts_the_configured_http_limit(): void
    {
        config(['pricing.timeout' => 8]);
        $key = CachedPricingClient::cacheKey('EURUSD');
        Http::fake(function (Request $request) use ($key) {
            $this->assertGreaterThan(8000, $this->redis->pttl($key));
            throw new NetworkTimeoutException('private upstream details', $request->toPsrRequest());
        });

        $this->assertFailure(PricingFailure::Timeout, ['EURUSD']);
        $this->assertFailure(PricingFailure::Timeout, ['EURUSD']);
        $this->assertStringNotContainsString('private upstream details', $this->redis->get($key));
        Http::assertSentCount(1);
    }

    public function test_late_owner_cannot_overwrite_a_replacement_quote(): void
    {
        $key = CachedPricingClient::cacheKey('EURUSD');
        $replacement = Quote::fromValues('EURUSD', '1.20000', '1.20001', '2026-11-30T09:15:03Z');
        Http::fake(function () use ($key, $replacement) {
            $this->assertStringStartsWith('loading:', $this->redis->get($key));
            $this->redis->setex($key, 5, json_encode($replacement));

            return Http::response($this->fixture);
        });

        $this->assertSame('1.20000', $this->client->getQuotes(['EURUSD'])->get('EURUSD')->bid);
        $this->assertSame('1.20000', $this->client->getQuotes(['EURUSD'])->get('EURUSD')->bid);
        Http::assertSentCount(1);
    }

    public function test_a_slow_refresh_does_not_return_a_previously_cached_quote_after_expiry(): void
    {
        $key = CachedPricingClient::cacheKey('EURUSD');
        $old = Quote::fromValues('EURUSD', '1.10000', '1.10001', '2026-11-30T09:15:01Z');
        $this->redis->setex($key, 5, json_encode($old));
        Http::fake(function () use ($key) {
            $this->redis->del($key);

            return Http::response($this->fixture);
        });

        $error = $this->assertFailure(PricingFailure::Busy, ['EURUSD', 'XAUUSD']);
        $this->assertNull($error->available->get('EURUSD'));
        $this->assertSame('2651.20', $error->available->get('XAUUSD')->bid);
        Http::assertSentCount(1);
    }

    public static function cooldowns(): iterable
    {
        yield 'normal omission' => [null];
        yield 'SOAP fault' => [PricingFailure::SoapFault];
        yield 'timeout' => [PricingFailure::Timeout];
    }

    #[DataProvider('cooldowns')]
    public function test_cooldown_expiry_during_a_sibling_refresh_preserves_the_observed_outcome(?PricingFailure $reason): void
    {
        $key = CachedPricingClient::cacheKey('GBPUSD');
        $this->redis->setex($key, 1, $reason ? 'failure:'.$reason->value : 'missing');
        Http::fake(function (Request $request) use ($key) {
            $this->assertStringNotContainsString('GBPUSD', $request->body());
            // Simulate Redis expiring the marker while the network call is in flight.
            $this->redis->del($key);

            return Http::response($this->fixture);
        });

        $symbols = ['GBPUSD', 'EURUSD'];
        $quotes = $reason
            ? $this->assertFailure($reason, $symbols)->available
            : $this->client->getQuotes($symbols);
        $this->assertSame('1.08430', $quotes->get('EURUSD')->bid);
        $this->assertNull($quotes->get('GBPUSD'));
        $this->assertNull($this->redis->get($key));
        Http::assertSentCount(1);
    }

    public function test_a_published_fault_survives_expiry_while_waiting_for_another_owner(): void
    {
        $pending = CachedPricingClient::cacheKey('EURUSD');
        $fault = CachedPricingClient::cacheKey('XAUUSD');
        $this->redis->setex($pending, 5, 'loading:other');
        Http::fake([config('pricing.endpoint') => Http::response(
            file_get_contents(resource_path('fixtures/pricing/get-quotes-fault.xml')), 500
        )]);

        // After the first read, expire our fault and let the other owner finish.
        $this->redis->setEventDispatcher(app('events'));
        $this->redis->listen(function (CommandExecuted $event) use ($pending, $fault) {
            if ($event->command === 'mget' && $this->redis->get($pending) === 'loading:other') {
                $this->assertSame('failure:'.PricingFailure::SoapFault->value, $this->redis->get($fault));
                $this->redis->del($fault);
                $quote = Quote::fromValues('EURUSD', '1.08430', '1.08434', '2026-11-30T09:15:02Z');
                $this->redis->setex($pending, 5, json_encode($quote));
            }
        });

        $error = $this->assertFailure(PricingFailure::SoapFault, ['EURUSD', 'XAUUSD']);
        $this->assertSame('1.08430', $error->available->get('EURUSD')->bid);
        $this->assertNull($error->available->get('XAUUSD'));
        $this->assertNull($this->redis->get($fault));
        Http::assertSentCount(1);
    }

    public function test_a_new_quote_supersedes_a_previously_observed_failure(): void
    {
        $key = CachedPricingClient::cacheKey('EURUSD');
        $this->redis->setex($key, 1, 'failure:'.PricingFailure::Timeout->value);
        Http::fake(function () use ($key) {
            $quote = Quote::fromValues('EURUSD', '1.20000', '1.20001', '2026-11-30T09:15:03Z');
            $this->redis->setex($key, 5, json_encode($quote));

            return Http::response($this->fixture);
        });

        $quotes = $this->client->getQuotes(['EURUSD', 'XAUUSD']);
        $this->assertSame('1.20000', $quotes->get('EURUSD')->bid);
        $this->assertSame('2651.20', $quotes->get('XAUUSD')->bid);
        Http::assertSentCount(1);
    }

    public static function peerResults(): iterable
    {
        yield 'omission' => ['success', null, false];
        yield 'fault' => ['fault', PricingFailure::SoapFault, false];
        yield 'another owner finishes a retry too' => ['fault', PricingFailure::SoapFault, true];
    }

    #[DataProvider('peerResults')]
    public function test_a_peer_can_finish_and_its_cooldown_expire_during_our_own_request(
        string $fixture, ?PricingFailure $reason, bool $retry,
    ): void {
        $gate = 'test:pricing:'.$this->feedId;
        $peerKey = CachedPricingClient::cacheKey('GBPUSD');
        $worker = fn (string $response) => new Process(
            [PHP_BINARY, base_path('tests/Support/fetch-quotes.php'), $this->feedId, $response, 'GBPUSD'],
            base_path(),
            ['APP_ENV' => 'testing'],
            timeout: 15,
        );
        $peer = $worker($fixture);
        $peer->start();
        try {
            $this->assertTrue($peer->waitUntil(fn ($type, $line) => trim($line) === 'reserved'));
            Http::fake(function () use ($peer, $peerKey, $gate, $reason, $retry, $worker) {
                $this->redis->setex($gate, 10, 'go');
                $this->assertSame(0, $peer->wait(), $peer->getErrorOutput());
                $this->assertSame($reason ? 'failure:'.$reason->value : 'missing', $this->redis->get($peerKey));
                $this->redis->del($peerKey);
                if ($retry) {
                    $worker('success')->mustRun();
                    $this->assertSame('missing', $this->redis->get($peerKey));
                    $this->redis->del($peerKey);
                }

                return Http::response($this->fixture);
            });

            $symbols = ['EURUSD', 'GBPUSD'];
            $quotes = $reason
                ? $this->assertFailure($reason, $symbols)->available
                : $this->client->getQuotes($symbols);
            $this->assertSame('1.08430', $quotes->get('EURUSD')->bid);
            $this->assertNull($quotes->get('GBPUSD'));
            Http::assertSentCount(1);
        } finally {
            $peer->stop(0);
            $this->redis->del($gate);
        }
    }

    public function test_a_waiter_never_accepts_an_outcome_for_a_different_lease(): void
    {
        $key = CachedPricingClient::cacheKey('GBPUSD');
        $this->redis->setex($key, 5, 'loading:new');
        $this->redis->setex($key.':outcome:loading:old', 5, 'missing');
        $this->beforeApplicationDestroyed(fn () => $this->redis->del($key.':outcome:loading:old'));
        Http::fake(function () use ($key) {
            $this->redis->del($key);

            return Http::response($this->fixture);
        });

        $error = $this->assertFailure(PricingFailure::Busy, ['GBPUSD', 'EURUSD']);
        $this->assertSame('1.08430', $error->available->get('EURUSD')->bid);
        Http::assertSentCount(1);
    }

    public function test_waiters_share_one_deadline_and_leave_another_owners_leases_intact(): void
    {
        $keys = array_map(CachedPricingClient::cacheKey(...), ['EURUSD', 'XAUUSD']);
        foreach ($keys as $key) {
            $this->redis->setex($key, 10, 'loading:other');
        }

        $start = hrtime(true);
        $this->assertFailure(PricingFailure::Busy, ['EURUSD', 'XAUUSD']);
        $elapsed = (hrtime(true) - $start) / 1e9;
        $this->assertGreaterThanOrEqual(2.4, $elapsed);
        $this->assertLessThan(4.5, $elapsed);
        $this->assertSame(['loading:other', 'loading:other'], $this->redis->mget($keys));
        Http::assertNothingSent();
    }

    public function test_an_outage_never_sends_uncoordinated_requests_to_soap(): void
    {
        Redis::shouldReceive('connection')->once()->with('pricing')->andThrow(new RedisException('private details'));
        $this->assertCount(0, $this->client->getQuotes([]));
        $this->assertFailure(PricingFailure::InvalidSymbol, ['EURUSD', 'bad symbol']);
        $this->assertFailure(PricingFailure::Cache, ['EURUSD']);
        Http::assertNothingSent();
    }

    public function test_invalid_cache_values_never_become_display_prices(): void
    {
        $key = CachedPricingClient::cacheKey('EURUSD');
        $this->redis->setex($key, 5, '{"symbol":"XAUUSD","bid":"123","ask":"124","timestamp":"2026-01-01T00:00:00Z"}');
        $this->assertFailure(PricingFailure::Cache, ['EURUSD']);
        $this->redis->setex($key, 5, '{"symbol":"EURUSD","bid":1.1,"ask":"1.2","timestamp":"2026-01-01T00:00:00Z"}');
        $this->assertFailure(PricingFailure::InvalidResponse, ['EURUSD']);
        Http::assertNothingSent();
    }

    public static function corruptEntries(): iterable
    {
        yield 'malformed JSON' => ['{', PricingFailure::Cache];
        yield 'wrong symbol' => ['{"symbol":"GBPUSD","bid":"123","ask":"124","timestamp":"2026-01-01T00:00:00Z"}', PricingFailure::Cache];
        yield 'crossed spread' => ['{"symbol":"XAUUSD","bid":"125","ask":"124","timestamp":"2026-01-01T00:00:00Z"}', PricingFailure::InvalidResponse];
        yield 'numeric bid' => ['{"symbol":"XAUUSD","bid":123,"ask":"124","timestamp":"2026-01-01T00:00:00Z"}', PricingFailure::InvalidResponse];
    }

    public function test_a_non_string_key_cannot_abort_a_batch_or_strand_a_reservation(): void
    {
        $bad = CachedPricingClient::cacheKey('GBPUSD');
        $this->redis->hset($bad, 'unexpected', 'value');
        Http::fake([config('pricing.endpoint') => Http::response($this->fixture)]);
        $this->client->getQuotes(['EURUSD']);

        foreach ([['EURUSD', 'XAUUSD', 'GBPUSD'], ['GBPUSD', 'XAUUSD', 'EURUSD']] as $symbols) {
            $error = $this->assertFailure(PricingFailure::Cache, $symbols);
            $this->assertCount(2, $error->available);
            $this->assertSame('1.08430', $error->available->get('EURUSD')->bid);
            $this->assertSame('2651.20', $error->available->get('XAUUSD')->bid);
        }
        $this->assertSame('value', $this->redis->hget($bad, 'unexpected'));
        $this->assertCount(1, $this->client->getQuotes(['XAUUSD']));
        Http::assertSentCount(2);
    }

    #[DataProvider('corruptEntries')]
    public function test_corrupt_entries_preserve_valid_quotes_in_either_order(string $corrupt, PricingFailure $reason): void
    {
        $good = Quote::fromValues('EURUSD', '1.08430', '1.08434', '2026-11-30T09:15:02Z');
        $this->redis->setex(CachedPricingClient::cacheKey('EURUSD'), 5, json_encode($good));
        $this->redis->setex(CachedPricingClient::cacheKey('XAUUSD'), 5, $corrupt);

        foreach ([['XAUUSD', 'EURUSD'], ['EURUSD', 'XAUUSD']] as $symbols) {
            $error = $this->assertFailure($reason, $symbols);
            $this->assertCount(1, $error->available);
            $this->assertSame('1.08430', $error->available->get('EURUSD')->bid);
            $this->assertNull($error->available->get('XAUUSD'));
        }
        Http::assertNothingSent();
    }

    public function test_a_different_feed_or_environment_cannot_reuse_quotes(): void
    {
        Http::fake([config('pricing.endpoint') => Http::response($this->fixture)]);
        $this->client->getQuotes(['EURUSD']);
        $original = CachedPricingClient::cacheKey('EURUSD');
        config(['pricing.endpoint' => 'https://second.example.test/soap']);
        $this->assertNotSame($original, CachedPricingClient::cacheKey('EURUSD'));
        config(['pricing.endpoint' => null, 'app.env' => 'production']);
        $this->assertFailure(PricingFailure::Configuration, ['EURUSD']);
        Http::assertSentCount(1);
    }

    private function assertFailure(PricingFailure $reason, array $symbols): PricingException
    {
        try {
            $this->client->getQuotes($symbols);
            $this->fail('Expected a pricing failure');
        } catch (PricingException $error) {
            $this->assertSame($reason, $error->reason);
            $this->assertSame($reason->value, $error->getMessage());
            $this->assertNull($error->getPrevious());

            return $error;
        }
    }
}
