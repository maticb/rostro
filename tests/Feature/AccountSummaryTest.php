<?php

namespace Tests\Feature;

use App\Models\TradingAccount;
use App\Services\Pricing\PricingClient;
use App\Services\Trades\TradeEventProcessor;
use App\Services\Trades\TradeEventResult;
use Illuminate\Support\Facades\DB;
use Tests\Support\TradeEvents;

class AccountSummaryTest extends TradingTestCase
{
    private const string NOVEMBER = '?from=2026-11-01&to=2026-11-30';

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->url = "/api/accounts/{$this->primary->id}/summary";
    }

    private function authenticate(): void
    {
        $this->withToken($this->primary->user->createToken('test')->plainTextToken);
    }

    private function closed(
        int $ticket,
        string $symbol,
        string $profit,
        string $volume = '1',
        string $at = '2026-11-30T12:00:00Z',
        ?TradingAccount $account = null,
    ): void {
        ($account ?? $this->primary)->positions()->create([
            'position_id' => $ticket, 'symbol' => $symbol, 'side' => 'buy',
            'volume' => $volume, 'open_price' => '1', 'close_price' => '1.1',
            'profit' => $profit, 'opened_at' => '2024-01-01T00:00:00Z', 'closed_at' => $at,
        ]);
    }

    public function test_authentication_and_ownership_precede_validation(): void
    {
        $this->get($this->url)->assertUnauthorized()->assertExactJson(['message' => 'Unauthorized']);
        $this->withToken('invalid')->get($this->url.self::NOVEMBER)->assertUnauthorized();
        $this->authenticate();
        $bob = TradingAccount::where('login', 5012347)->sole();
        foreach ([$bob->id, PHP_INT_MAX, str_repeat('9', 40)] as $id) {
            foreach ([self::NOVEMBER, '?from=bad&to[]=bad'] as $query) {
                $this->get("/api/accounts/{$id}/summary".$query)
                    ->assertNotFound()->assertExactJson(['message' => 'Not Found']);
            }
        }
    }

    public function test_both_dates_are_required_from_the_query_string_only(): void
    {
        $this->authenticate();
        $this->get($this->url)->assertUnprocessable()
            ->assertJsonStructure(['message', 'errors'])->assertJsonValidationErrors(['from', 'to']);
        $this->get($this->url.'?from=2026-11-01')->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->get($this->url.'?to=2026-11-30')->assertUnprocessable()->assertJsonValidationErrors('from');
        $body = ['from' => '2026-11-01', 'to' => '2026-11-30'];
        $this->json('GET', $this->url, $body)->assertUnprocessable()->assertJsonValidationErrors(['from', 'to']);
        $this->json('GET', $this->url.'?from=2026-11-30&to=2026-11-29', $body)
            ->assertUnprocessable()->assertJsonValidationErrors('to');
    }

    public function test_invalid_calendar_dates_and_non_date_inputs_return_validation_errors(): void
    {
        $this->authenticate();
        foreach (['', '2026-02-29', '2026-04-31', '0000-01-01', '2026-1-01', '2026-01-01T00:00:00Z',
            '2026-01-01%00x', 'yesterday', '10000-01-01'] as $value) {
            $this->getJson($this->url."?from=$value&to=2026-11-30")
                ->assertUnprocessable()->assertJsonValidationErrors('from');
            $this->getJson($this->url."?from=2026-01-01&to=$value")
                ->assertUnprocessable()->assertJsonValidationErrors('to');
        }
        $this->get($this->url.'?from[]=2026-11-01&to=2026-11-30')
            ->assertUnprocessable()->assertJsonValidationErrors('from');
        $this->get($this->url.'?from=2026-11-01&to[]=2026-11-30')
            ->assertUnprocessable()->assertJsonValidationErrors('to');
    }

    public function test_summary_groups_only_the_selected_accounts_closes_with_one_aggregate(): void
    {
        $this->authenticate();
        $this->mock(PricingClient::class)->shouldNotReceive('getQuotes');
        $secondary = TradingAccount::where('login', 5012346)->sole();
        $bob = TradingAccount::where('login', 5012347)->sole();
        $this->closed(1, 'XAUUSD', '-1.00000001', '0.1');
        $this->closed(2, 'EURUSD', '1.005', '1.00000001');
        $this->closed(3, 'EURUSD', '-0.005', '2.5');
        $this->closed(4, 'GBPUSD', '0');
        $this->closed(1, 'EURUSD', '200', account: $secondary);
        $this->closed(1, 'EURUSD', '300', account: $bob);

        DB::enableQueryLog();
        $this->get($this->url.self::NOVEMBER)->assertOk()->assertExactJson(['data' => [
            ['symbol' => 'EURUSD', 'trade_count' => 2, 'total_volume' => '3.50000001', 'realised_profit' => '1.00000000'],
            ['symbol' => 'GBPUSD', 'trade_count' => 1, 'total_volume' => '1.00000000', 'realised_profit' => '0.00000000'],
            ['symbol' => 'XAUUSD', 'trade_count' => 1, 'total_volume' => '0.10000000', 'realised_profit' => '-1.00000001'],
        ]]);
        $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql) => str_contains($sql, 'positions'));
        DB::disableQueryLog();
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('group by', strtolower($queries->first()));
        $this->get("/api/accounts/{$secondary->id}/summary".self::NOVEMBER)->assertOk()->assertExactJson(['data' => [
            ['symbol' => 'EURUSD', 'trade_count' => 1, 'total_volume' => '1.00000000', 'realised_profit' => '200.00000000'],
        ]]);
    }

    public function test_utc_day_includes_both_boundary_microseconds_across_time_zones(): void
    {
        $this->authenticate();
        $this->closed(1, 'EURUSD', '100', at: '2024-02-28T23:59:59.999999Z');
        $this->closed(2, 'EURUSD', '1', at: '2024-02-28T19:00:00-05:00');
        $this->closed(3, 'EURUSD', '2', at: '2024-03-01T00:59:59.999999+01:00');
        $this->closed(4, 'EURUSD', '200', at: '2024-03-01T00:00:00Z');
        DB::statement("SET LOCAL TIME ZONE 'America/New_York'");

        $this->get($this->url.'?from=2024-02-29&to=2024-02-29')->assertOk()->assertExactJson(['data' => [
            ['symbol' => 'EURUSD', 'trade_count' => 2, 'total_volume' => '2.00000000', 'realised_profit' => '3.00000000'],
        ]]);
        $this->get($this->url.'?from=0001-01-01&to=9999-12-31')->assertOk()
            ->assertJsonPath('data.0.trade_count', 4)->assertJsonPath('data.0.realised_profit', '303.00000000');
    }

    public function test_aggregates_can_exceed_row_precision_and_keep_literal_symbol_names(): void
    {
        $this->authenticate();
        $this->closed(1, '000123', '9999999999999999.99999999', '9999999999.99999999');
        $this->closed(2, '000123', '0.00000002', '0.00000002');
        $this->closed(3, 'US.500', '-0.00000001');

        $this->get($this->url.self::NOVEMBER)->assertOk()->assertExactJson(['data' => [
            ['symbol' => '000123', 'trade_count' => 2, 'total_volume' => '10000000000.00000001', 'realised_profit' => '10000000000000000.00000001'],
            ['symbol' => 'US.500', 'trade_count' => 1, 'total_volume' => '1.00000000', 'realised_profit' => '-0.00000001'],
        ]]);
    }

    public function test_a_deferred_close_across_utc_midnight_counts_once_on_the_close_day(): void
    {
        $this->authenticate();
        $processor = app(TradeEventProcessor::class);
        $open = TradeEvents::open();
        $open['occurred_at'] = '2026-11-30T23:59:59.999999Z';
        $close = TradeEvents::close();
        $close['occurred_at'] = '2026-12-01T01:00:00+01:00';
        $closeJson = json_encode($close, JSON_THROW_ON_ERROR);
        $openDay = $this->url.'?from=2026-11-30&to=2026-11-30';
        $closeDay = $this->url.'?from=2026-12-01&to=2026-12-01';

        $processor->process('5012345', json_encode(TradeEvents::adjustment('100'), JSON_THROW_ON_ERROR));
        $this->assertSame(TradeEventResult::Deferred, $processor->process('5012345', $closeJson));
        $this->assertSame(TradeEventResult::Duplicate, $processor->process('5012345', $closeJson));
        $this->get($openDay)->assertOk()->assertExactJson(['data' => []]);
        $this->get($closeDay)->assertOk()->assertExactJson(['data' => []]);

        $this->assertSame(TradeEventResult::Applied, $processor->process('5012345', json_encode($open, JSON_THROW_ON_ERROR)));
        $this->assertSame(TradeEventResult::Duplicate, $processor->process('5012345', $closeJson));
        $this->get($openDay)->assertOk()->assertExactJson(['data' => []]);
        $this->get($closeDay)->assertOk()->assertExactJson(['data' => [
            ['symbol' => 'EURUSD', 'trade_count' => 1, 'total_volume' => '1.50000000', 'realised_profit' => '-12.34000001'],
        ]]);
        $this->assertSame('10087.65999999', $this->primary->refresh()->balance);
        $this->assertSame($this->primary->balance, $this->primary->ledgerEntries()->sum('amount'));
    }

    public function test_summary_returns_all_groups_as_the_number_of_symbols_grows(): void
    {
        $this->authenticate();
        $first = 1;
        foreach ([20, 1000, 10000] as $count) {
            // Fixed-width symbols and amounts isolate the cost of each extra group.
            DB::insert(<<<'SQL'
                INSERT INTO positions (account_id, position_id, symbol, side, volume, open_price,
                                       close_price, profit, opened_at, closed_at)
                SELECT ?, n, 'SYM' || lpad(n::text, 5, '0'), 'buy', 0.25, 1.05, 1.04, -1.25,
                       '2026-11-01 09:00:00+00', '2026-11-01 10:00:00+00'
                FROM generate_series(?::int, ?::int) AS series(n)
                SQL, [$this->primary->id, $first, $count]);
            $first = $count + 1;

            $response = $this->get($this->url.self::NOVEMBER)->assertOk()->assertJsonCount($count, 'data');
            $this->assertSame(
                array_map(fn (int $n) => sprintf('SYM%05d', $n), range(1, $count)),
                array_column($response->json('data'), 'symbol'),
            );
            if (getenv('REPORT_SUMMARY_BYTES') === '1') {
                fwrite(STDOUT, sprintf("%d symbols: %d bytes\n", $count, strlen($response->getContent())));
            }
        }
    }
}
