<?php

namespace Tests\Feature;

use App\Models\TradingAccount;
use App\Services\Pricing\CachedPricingClient;
use App\Services\Pricing\PricingClient;
use App\Services\Pricing\PricingException;
use App\Services\Pricing\PricingFailure;
use App\Services\Pricing\Quote;
use App\Services\Pricing\QuoteMap;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RedisException;
use RuntimeException;

class PositionQuotesTest extends TradingTestCase
{
    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->url = "/api/accounts/{$this->primary->id}/positions";
        Http::preventStrayRequests();
        config(['pricing.endpoint' => 'https://'.bin2hex(random_bytes(8)).'.example.test/soap']);
    }

    private function authenticate(): void
    {
        Auth::forgetGuards();
        $this->withToken($this->primary->user->createToken('test')->plainTextToken);
    }

    private function open(int $ticket, string $symbol): void
    {
        $this->primary->positions()->create([
            'position_id' => $ticket, 'symbol' => $symbol, 'side' => 'buy',
            'volume' => '0.5', 'open_price' => '1.23', 'opened_at' => now(),
        ]);
    }

    private function cleanUpQuotes(string ...$symbols): void
    {
        $keys = array_map(CachedPricingClient::cacheKey(...), $symbols);
        $this->beforeApplicationDestroyed(fn () => Redis::connection('pricing')->del(...$keys));
    }

    public function test_default_and_disabled_queries_keep_the_original_contract_and_skip_pricing(): void
    {
        $this->authenticate();
        $this->mock(PricingClient::class)->shouldNotReceive('getQuotes');
        $original = $this->getJson($this->url)->assertOk()->json();
        $this->assertSame(['data'], array_keys($original));
        $this->getJson($this->url.'?include_quotes=0')->assertOk()->assertExactJson($original);
        $this->json('GET', $this->url, ['include_quotes' => '1'])->assertOk()->assertExactJson($original);
    }

    public function test_only_authorized_valid_queries_can_request_prices(): void
    {
        $this->mock(PricingClient::class)->shouldNotReceive('getQuotes');
        $this->getJson($this->url.'?include_quotes=1')->assertUnauthorized();
        $this->authenticate();
        $bob = TradingAccount::where('login', 5012347)->sole();
        foreach ([$bob->id, PHP_INT_MAX] as $account) {
            foreach (['1', 'invalid'] as $flag) {
                $this->getJson("/api/accounts/$account/positions?include_quotes=$flag")
                    ->assertNotFound()->assertExactJson(['message' => 'Not Found']);
            }
        }
        foreach (['=', '=true', '=2', '=01', '[]=1'] as $invalid) {
            $this->getJson($this->url.'?include_quotes'.$invalid)
                ->assertUnprocessable()->assertJsonValidationErrors('include_quotes');
        }
        $this->getJson($this->url.'?include_quotes=1&symbol[]=EURUSD')
            ->assertUnprocessable()->assertJsonValidationErrors('symbol');
        $this->getJson($this->url.'?include_quotes=1&after=-1')
            ->assertUnprocessable()->assertJsonValidationErrors('after');
    }

    public function test_empty_pages_have_an_empty_quote_object_without_pricing_io(): void
    {
        $this->authenticate();
        $this->mock(PricingClient::class)->shouldNotReceive('getQuotes');
        foreach (['symbol=UNKNOWN', 'after=99887767'] as $filter) {
            $response = $this->getJson($this->url.'?include_quotes=1&'.$filter)
                ->assertOk()->assertJsonCount(0, 'data')->assertJsonMissingPath('next_after');
            $this->assertSame('{}', json_encode($response->getData()->quotes));
        }
    }

    public function test_real_pricing_preserves_positions_and_fetches_only_distinct_open_symbols_once(): void
    {
        $this->authenticate();
        $this->open(1, 'EURUSD');
        $this->open(2, 'GBPUSD');
        $this->primary->positions()->create([
            'position_id' => 3, 'symbol' => 'CLOSED', 'side' => 'sell', 'volume' => '1',
            'open_price' => '1', 'close_price' => '1', 'opened_at' => '2026-01-01', 'closed_at' => '2026-01-02',
        ]);
        $original = $this->getJson($this->url)->assertOk()->json();
        $this->cleanUpQuotes('EURUSD', 'GBPUSD', 'XAUUSD');
        Http::fake([config('pricing.endpoint') => Http::response(
            file_get_contents(resource_path('fixtures/pricing/get-quotes-success.xml'))
        )]);

        $quotes = [
            'EURUSD' => ['status' => 'available', 'bid' => '1.08430', 'ask' => '1.08434', 'timestamp' => '2026-11-30T09:15:02.000000Z'],
            'GBPUSD' => ['status' => 'unavailable'],
            'XAUUSD' => ['status' => 'available', 'bid' => '2651.20', 'ask' => '2651.55', 'timestamp' => '2026-11-30T09:15:02.000000Z'],
        ];
        $this->getJson($this->url.'?include_quotes=1')->assertOk()->assertExactJson($original + ['quotes' => $quotes]);
        $this->getJson($this->url.'?symbol=EURUSD&include_quotes=1')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('quotes', ['EURUSD' => $quotes['EURUSD']]);
        $this->getJson($this->url)->assertOk()->assertExactJson($original);
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) {
            preg_match_all('~<px:Symbol>([^<]+)</px:Symbol>~', $request->body(), $matches);

            return $matches[1] === ['EURUSD', 'GBPUSD', 'XAUUSD'];
        });
    }

    public function test_a_filtered_price_survives_a_soap_fault_for_the_remaining_symbol(): void
    {
        $this->authenticate();
        $this->cleanUpQuotes('EURUSD', 'XAUUSD');
        Http::fakeSequence()
            ->push(file_get_contents(resource_path('fixtures/pricing/get-quotes-success.xml')))
            ->push(file_get_contents(resource_path('fixtures/pricing/get-quotes-fault.xml')), 500);

        $first = $this->getJson($this->url.'?include_quotes=1&symbol=EURUSD')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonCount(1, 'quotes')
            ->assertJsonPath('quotes.EURUSD.bid', '1.08430');
        $this->getJson($this->url.'?include_quotes=1')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('quotes', [
                'EURUSD' => $first->json('quotes.EURUSD'),
                'XAUUSD' => ['status' => 'unavailable'],
            ])->assertDontSee('Pricing engine unavailable');

        Http::assertSentInOrder([
            fn (Request $request) => str_contains($request->body(), 'EURUSD') && ! str_contains($request->body(), 'XAUUSD'),
            fn (Request $request) => str_contains($request->body(), 'XAUUSD') && ! str_contains($request->body(), 'EURUSD'),
        ]);
    }

    public function test_only_visible_page_symbols_are_priced_and_the_cursor_survives_failure(): void
    {
        $this->authenticate();
        $rows = [];
        foreach (range(1, 100) as $ticket) {
            $rows[] = [
                'account_id' => $this->primary->id, 'position_id' => $ticket, 'symbol' => 'GBPUSD',
                'side' => 'buy', 'volume' => '1', 'open_price' => '1', 'opened_at' => now(),
            ];
        }
        $this->primary->positions()->insert($rows);
        $pricing = $this->mock(PricingClient::class);
        $pricing->shouldReceive('getQuotes')->once()->with(['GBPUSD'])
            ->andThrow(new PricingException(PricingFailure::Timeout));
        $pricing->shouldReceive('getQuotes')->once()->with(['EURUSD', 'XAUUSD'])->andReturn(new QuoteMap);

        $first = $this->getJson($this->url.'?include_quotes=1')->assertOk()
            ->assertJsonCount(100, 'data')->assertJsonPath('next_after', '100')
            ->assertJsonPath('quotes', ['GBPUSD' => ['status' => 'unavailable']]);
        $this->getJson($this->url.'?include_quotes=1&after='.$first->json('next_after'))->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonMissingPath('next_after')
            ->assertJsonPath('quotes', ['EURUSD' => ['status' => 'unavailable'], 'XAUUSD' => ['status' => 'unavailable']]);
    }

    public static function quoteLogCases(): iterable
    {
        yield 'available' => [true];
        yield 'timeout' => [false];
    }

    #[DataProvider('quoteLogCases')]
    public function test_a_failing_log_cannot_discard_positions_or_prices(bool $available): void
    {
        $this->authenticate();
        $rows = $this->getJson($this->url)->assertOk()->json('data');
        $call = $this->mock(PricingClient::class)->shouldReceive('getQuotes')->once();
        if ($available) {
            $call->andReturn(new QuoteMap(Quote::fromValues('EURUSD', '1', '2', '2026-11-30T09:15:02Z')));
        } else {
            $call->andThrow(new PricingException(PricingFailure::Timeout));
        }
        Log::spy();
        Log::shouldReceive('log')->once()->andThrow(new RuntimeException('log unavailable'));
        $this->getJson($this->url.'?include_quotes=1')->assertOk()
            ->assertJsonPath('data', $rows)
            ->assertJsonPath('quotes.EURUSD.status', $available ? 'available' : 'unavailable')
            ->assertDontSee('log unavailable');
    }

    public function test_partial_failures_keep_valid_quotes_and_log_only_safe_diagnostics(): void
    {
        $this->authenticate();
        $available = new QuoteMap(
            Quote::fromValues('EURUSD', '1.08430', '1.08434', '2026-11-30T09:15:02.123456Z'),
            Quote::fromValues('UNREQUESTED', '1', '2', '2026-11-30T09:15:02Z'),
        );
        $this->mock(PricingClient::class)->shouldReceive('getQuotes')->once()->with(['EURUSD', 'XAUUSD'])
            ->andThrow(new PricingException(PricingFailure::SoapFault, $available));
        Log::spy();

        $this->getJson($this->url.'?include_quotes=1')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('quotes', [
                'EURUSD' => ['status' => 'available', 'bid' => '1.08430', 'ask' => '1.08434', 'timestamp' => '2026-11-30T09:15:02.123456Z'],
                'XAUUSD' => ['status' => 'unavailable'],
            ])->assertDontSee('SoapFault')->assertDontSee('UNREQUESTED');
        Log::shouldHaveReceived('log')->once()->with('warning', 'pricing.positions', Mockery::on(
            fn (array $context) => is_int($context['duration_ms']) && $context['duration_ms'] >= 0
                && $context === ['requested' => 2, 'available' => 1, 'unavailable' => 1, 'failure' => 'SoapFault', 'duration_ms' => $context['duration_ms']]
        ));
    }

    public function test_redis_outage_returns_positions_without_direct_soap_calls_or_failure_details(): void
    {
        $this->authenticate();
        $original = $this->getJson($this->url)->assertOk()->json();
        Redis::shouldReceive('connection')->once()->with('pricing')->andThrow(new RedisException('private endpoint'));
        $this->getJson($this->url.'?include_quotes=1')->assertOk()->assertExactJson($original + ['quotes' => [
            'EURUSD' => ['status' => 'unavailable'], 'XAUUSD' => ['status' => 'unavailable'],
        ]])->assertDontSee('private endpoint');
        Http::assertNothingSent();
    }

    public function test_numeric_and_dotted_symbols_remain_literal_object_keys(): void
    {
        $this->authenticate();
        $this->open(1, '0');
        $this->open(2, '000123');
        $this->open(3, 'US.500');
        $this->mock(PricingClient::class)->shouldReceive('getQuotes')->twice()->andReturn(new QuoteMap);
        $single = $this->getJson($this->url.'?include_quotes=1&symbol=0')->assertOk()->getData()->quotes;
        $this->assertIsObject($single);
        $this->assertSame('unavailable', $single->{'0'}->status);
        $all = $this->getJson($this->url.'?include_quotes=1')->assertOk()->getData()->quotes;
        $this->assertSame('unavailable', $all->{'000123'}->status);
        $this->assertSame('unavailable', $all->{'US.500'}->status);
    }
}
