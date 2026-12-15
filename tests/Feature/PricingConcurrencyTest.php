<?php

namespace Tests\Feature;

use App\Services\Pricing\CachedPricingClient;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class PricingConcurrencyTest extends TestCase
{
    public static function bursts(): iterable
    {
        yield 'one symbol' => ['success', array_fill(0, 4, ['EURUSD'])];
        yield 'overlapping batches' => ['success', [['EURUSD'], ['XAUUSD', 'EURUSD'], ['EURUSD', 'XAUUSD'], ['XAUUSD']]];
        yield 'upstream failure' => ['fault', array_fill(0, 4, ['EURUSD'])];
    }

    #[DataProvider('bursts')]
    public function test_a_burst_fetches_each_cold_symbol_once(string $fixture, array $requests): void
    {
        $id = bin2hex(random_bytes(8));
        $gate = 'test:pricing:'.$id;
        config(['pricing.endpoint' => "https://$id.example.test/soap"]);
        $redis = Redis::connection('pricing');
        $symbols = array_values(array_unique(array_merge(...$requests)));
        $keys = array_map(CachedPricingClient::cacheKey(...), $symbols);
        $workers = [];
        $outcomes = [];
        try {
            foreach ($requests as $symbolsToRequest) {
                $worker = new Process(
                    [PHP_BINARY, base_path('tests/Support/fetch-quotes.php'), $id, $fixture, ...$symbolsToRequest],
                    base_path(),
                    ['APP_ENV' => 'testing'],
                    timeout: 15,
                );
                $worker->start();
                $workers[] = $worker;
            }

            // Hold the fake SOAP response until every process has seen the cold cache or lease.
            foreach ($workers as $worker) {
                $ready = $worker->waitUntil(fn ($type, $line) => $type === Process::OUT && trim($line) === 'reserved');
                $this->assertTrue($ready, $worker->getErrorOutput().$worker->getOutput());
            }
            foreach ($keys as $key) {
                $owner = $redis->get($key);
                $this->assertStringStartsWith('loading:', $owner);
                $outcomes[] = $key.':outcome:'.$owner;
                $this->assertGreaterThan(0, $redis->pttl($key));
            }
            $redis->setex($gate, 10, 'go');

            $fetched = [];
            foreach ($workers as $i => $worker) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput().$worker->getOutput());
                [, $output] = explode(PHP_EOL, $worker->getOutput(), 2);
                $result = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
                array_push($fetched, ...$result['fetched']);
                $this->assertSame($fixture === 'fault' ? 'SoapFault' : null, $result['error']);
                $this->assertEqualsCanonicalizing($fixture === 'fault' ? [] : $requests[$i], array_keys($result['quotes']));
                foreach ($result['quotes'] as $symbol => $quote) {
                    $this->assertSame($symbol === 'EURUSD' ? '1.08430' : '2651.20', $quote['bid']);
                }
            }
            $this->assertEqualsCanonicalizing($symbols, $fetched);
        } finally {
            foreach ($workers as $worker) {
                $worker->stop(0);
            }
            $redis->del($gate, ...$keys, ...$outcomes);
        }
    }
}
