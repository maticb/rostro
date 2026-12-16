<?php

namespace Tests\Feature;

use App\Services\Kafka\KafkaPublisher;
use App\Services\Trades\InvalidTradeEvent;
use App\Services\Trades\TradeEvent;
use App\Services\Trades\TradeEventProcessor;
use App\Services\Trades\TradeEventValidator;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class SimulateTradesTest extends TradingTestCase
{
    public function test_it_publishes_the_requested_mix_as_keyed_trade_events(): void
    {
        config(['kafka.trades' => 'test.trades']);
        $records = [];
        $this->mock(KafkaPublisher::class)->shouldReceive('publish')->times(500)
            ->with('test.trades', \Mockery::type('string'), \Mockery::type('string'))
            ->andReturnUsing(function ($topic, $key, $payload) use (&$records) {
                $records[] = [$key, $payload];
            });

        $this->artisan('trades:simulate --count=500')
            ->expectsOutput('Published 500 records to test.trades.')
            ->expectsOutput('Opens 235, closes 225 (25 sent before open), adjustments 10, duplicates 25, malformed 5.')
            ->assertSuccessful();

        $validator = app(TradeEventValidator::class);
        $currencies = DB::table('trading_accounts')->pluck('currency', 'login')->all();
        $seen = $opens = $closes = $adjustments = $logins = [];
        $duplicates = $early = $malformed = 0;
        foreach ($records as [$key, $payload]) {
            $logins[$key] = true;
            try {
                $event = $validator->parse($key, $payload);
            } catch (InvalidTradeEvent $error) {
                $this->assertSame('Invalid JSON', $error->getMessage());
                $malformed++;

                continue;
            }

            if (isset($seen[$event->id])) {
                $this->assertSame($seen[$event->id], [$key, $payload]);
                $duplicates++;

                continue;
            }
            $seen[$event->id] = [$key, $payload];
            $this->assertSame($currencies[$event->login], $event->currency);
            if ($event->type === TradeEvent::ADJUSTED) {
                $adjustments[] = $event->profit;
            } elseif ($event->type === TradeEvent::OPENED) {
                $opens[$event->positionId] = $event;
            } else {
                $closes[$event->positionId] = $event;
                if (! isset($opens[$event->positionId])) {
                    $early++;
                }
            }
        }

        $this->assertEqualsCanonicalizing([5012345, 5012346, 5012347], array_keys($logins));
        $this->assertSame([25, 25, 5], [$duplicates, $early, $malformed]);
        $this->assertCount(235, $opens);
        $this->assertCount(225, $closes);
        $this->assertEquals(['100.00000000' => 5, '-2.50000000' => 5], array_count_values($adjustments));
        foreach ($closes as $ticket => $close) {
            $this->assertMatchingTrade($opens[$ticket], $close);
        }
        $this->assertDatabaseCount('processed_events', 0);
        $this->assertDatabaseCount('ledger_entries', 3);
    }

    private function assertMatchingTrade(TradeEvent $open, TradeEvent $close): void
    {
        $this->assertSame(
            [$open->login, $open->symbol, $open->side, $open->volume],
            [$close->login, $close->symbol, $close->side, $close->volume],
        );
        $this->assertTrue($open->occurredAt->lessThan($close->occurredAt));
        $units = BigDecimal::of($open->volume)->multipliedBy(match ($open->symbol) {
            'EURUSD' => 100_000,
            'XAUUSD' => 100,
        });
        $delta = BigDecimal::of($close->price)->minus($open->price);
        $profit = $units->multipliedBy($open->side === 'buy' ? $delta : $delta->negated());
        if ($open->currency === 'EUR') {
            $this->assertSame('EURUSD', $open->symbol);
            $profit = $profit->dividedBy($close->price, 2, RoundingMode::HalfUp);
        }
        $this->assertSame((string) $profit->toScale(8), $close->profit);
    }

    public function test_short_runs_can_repeat_without_reusing_ids_or_stranding_early_closes(): void
    {
        $this->mock(KafkaPublisher::class)->shouldReceive('publish')->times(15)
            ->andReturnUsing($this->processValidRecord(...));

        $this->artisan('trades:simulate --count=1')
            ->expectsOutput('Published 1 record to mt5.trade-events.')
            ->assertSuccessful();
        $this->assertDatabaseCount('processed_events', 1);
        $this->artisan('trades:simulate --count=3')->assertSuccessful();
        $this->assertDatabaseCount('processed_events', 3);

        // The fifth slot can only hold an open. With six slots the reversed pair fits.
        $this->artisan('trades:simulate --count=5')->assertSuccessful();
        $this->assertDatabaseCount('pending_events', 0);
        $this->assertDatabaseCount('processed_events', 6);
        $this->artisan('trades:simulate --count=6')->assertSuccessful();
        $this->assertDatabaseCount('pending_events', 0);
        $this->assertDatabaseCount('processed_events', 10);
        $this->assertDatabaseCount('positions', 9);
        $this->assertDatabaseCount('ledger_entries', 7);
    }

    public function test_invalid_counts_never_publish(): void
    {
        $this->mock(KafkaPublisher::class)->shouldNotReceive('publish');
        foreach (['', '0', '-1', '1.5', '1e3', 'abc', '9223372036854775808'] as $value) {
            $this->artisan('trades:simulate', ['--count' => $value])
                ->expectsOutput('--count must be a positive integer.')
                ->assertExitCode(Command::INVALID);
        }
    }

    public static function unsafeEnvironments(): iterable
    {
        yield 'production runtime' => ['testing', 'production'];
        yield 'local override of production' => ['production', 'local'];
        yield 'testing override of production' => ['production', 'testing'];
    }

    #[DataProvider('unsafeEnvironments')]
    public function test_it_refuses_to_publish_outside_demo_environments(string $configured, string $runtime): void
    {
        $this->mock(KafkaPublisher::class)->shouldNotReceive('publish');
        config(['app.env' => $configured]);
        $this->app->detectEnvironment(fn () => $runtime);

        $this->artisan('trades:simulate --count=2')
            ->expectsOutput('Trade simulation is only available in local and testing environments.')
            ->assertExitCode(Command::FAILURE);
    }

    public function test_it_checks_all_seeded_accounts_before_first_delivery(): void
    {
        $this->mock(KafkaPublisher::class)->shouldNotReceive('publish');
        $this->primary->update(['login' => 7777777]);
        $this->artisan('trades:simulate')->assertFailed();
    }

    public function test_it_refuses_to_trade_on_a_demo_login_reassigned_to_someone_else(): void
    {
        $this->mock(KafkaPublisher::class)->shouldNotReceive('publish');
        DB::table('trading_accounts')->where('login', 5012347)->update(['user_id' => $this->primary->user_id]);
        $this->artisan('trades:simulate --count=1')->assertFailed();
    }

    public function test_producer_setup_failure_reports_no_sends_without_exposing_connection_details(): void
    {
        $this->app->bind(KafkaPublisher::class, function () {
            throw new RuntimeException('private connection details', 42);
        });

        $this->artisan('trades:simulate --count=2')
            ->expectsOutput('Kafka producer setup failed (code 42). No records were sent.')
            ->doesntExpectOutputToContain('private connection details')
            ->assertExitCode(Command::FAILURE);
    }

    public function test_it_stops_on_delivery_failure_and_reports_only_acknowledged_records(): void
    {
        $publisher = $this->mock(KafkaPublisher::class);
        $publisher->shouldReceive('publish')->once()->ordered();
        $publisher->shouldReceive('publish')->once()->ordered()->andThrow(new RuntimeException('private details', 42));
        $this->artisan('trades:simulate')
            ->expectsOutput('Kafka acknowledged 1 of 500 records. Stopped on delivery error 42.')
            ->doesntExpectOutputToContain('private details')
            ->assertFailed();
    }

    public function test_it_warns_that_a_new_run_cannot_settle_an_interrupted_pair(): void
    {
        // Record five is a close. Simulate losing the matching open before it reaches Kafka.
        $publisher = $this->mock(KafkaPublisher::class);
        $publisher->shouldReceive('publish')->times(5)->ordered()->andReturnUsing($this->processValidRecord(...));
        $publisher->shouldReceive('publish')->once()->ordered()->andThrow(new RuntimeException('delivery failed', 42));
        $publisher->shouldReceive('publish')->times(6)->ordered()->andReturnUsing($this->processValidRecord(...));

        $this->artisan('trades:simulate --count=6')
            ->expectsOutput('Kafka acknowledged 5 of 6 records. Stopped on delivery error 42.')
            ->expectsOutput('Check for pending closes. A new simulation uses fresh IDs and cannot resume this run.')
            ->assertFailed();

        $close = DB::table('pending_events')->sole();
        $this->assertDatabaseMissing('ledger_entries', ['event_id' => $close->event_id]);

        $this->artisan('trades:simulate --count=6')->assertSuccessful();
        $this->assertDatabaseCount('pending_events', 1);
        $this->assertDatabaseHas('pending_events', ['event_id' => $close->event_id]);
        $this->assertDatabaseMissing('ledger_entries', ['event_id' => $close->event_id]);
    }

    private function processValidRecord(string $topic, string $key, string $payload): void
    {
        if (json_validate($payload)) {
            app(TradeEventProcessor::class)->process($key, $payload);
        }
    }
}
