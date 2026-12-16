<?php

namespace Tests\Feature;

use App\Models\TradingAccount;
use App\Services\Trades\TradeEventProcessor;
use App\Services\Trades\TradeEventResult;
use Database\Seeders\PerformanceDataset;
use DomainException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TradeEvents;

class TradeConcurrencyTest extends DatabaseConcurrencyTestCase
{
    public function test_two_connections_apply_distinct_credits_and_one_shared_credit_once(): void
    {
        $shared = TradeEvents::adjustment('0.00000001');
        [$first, $second] = $this->race(
            [TradeEvents::adjustment('0.10'), $shared],
            [TradeEvents::adjustment('0.20'), $shared],
        );
        $this->assertSame('Applied', $first[0]);
        $this->assertSame('Applied', $second[0]);
        $this->assertEqualsCanonicalizing(['Applied', 'Duplicate'], [$first[1], $second[1]]);

        $account = TradingAccount::where('login', 5012345)->sole();
        $this->assertSame('10000.30000001', $account->balance);
        $this->assertSame($account->balance, $account->ledgerEntries()->sum('amount'));
        $this->assertSame(4, $account->ledgerEntries()->count());
        $this->assertDatabaseCount('processed_events', 3);
    }

    public function test_concurrent_credit_debit_and_replayed_close_reconcile_to_one_posting_each(): void
    {
        $processor = app(TradeEventProcessor::class);
        $processor->process('5012345', json_encode(TradeEvents::open(), JSON_THROW_ON_ERROR));
        $close = TradeEvents::close();
        $credit = TradeEvents::adjustment('20.00000002');
        $debit = TradeEvents::adjustment('-4.99999999');
        [$first, $second] = $this->race([$close, $credit], [$debit, $close]);

        $this->assertEqualsCanonicalizing(['Applied', 'Duplicate'], [$first[0], $second[1]]);
        $this->assertSame('Applied', $first[1]);
        $this->assertSame('Applied', $second[0]);
        $account = TradingAccount::where('login', 5012345)->sole();
        $this->assertSame('10002.66000002', $account->balance);
        $this->assertSame($account->balance, $account->ledgerEntries()->sum('amount'));
        $this->assertSame(4, $account->ledgerEntries()->count());
        foreach ([$close, $credit, $debit] as $event) {
            $posting = $account->ledgerEntries()->where('event_id', $event['event_id'])->sole();
            $this->assertSame($event['profit'], $posting->amount);
        }
        $this->assertDatabaseCount('processed_events', 4);
        $this->assertDatabaseCount('pending_events', 0);
    }

    public function test_concurrent_open_and_close_settle_once_in_either_lock_order(): void
    {
        [$open, $close] = $this->race([TradeEvents::open()], [TradeEvents::close()]);
        $this->assertSame(['Applied'], $open);
        $this->assertContains($close[0], ['Deferred', 'Applied']);

        $account = TradingAccount::where('login', 5012345)->sole();
        $this->assertNotNull($account->positions()->where('position_id', 456)->sole()->closed_at);
        $this->assertSame(1, $account->ledgerEntries()->where('position_id', 456)->count());
        $this->assertSame('9987.65999999', $account->balance);
        $this->assertSame($account->balance, $account->ledgerEntries()->sum('amount'));
        $this->assertSame(2, DB::table('processed_events')->whereNotNull('applied_at')->count());
        $this->assertDatabaseCount('pending_events', 0);
    }

    public function test_summary_sees_a_close_only_after_the_writer_commits(): void
    {
        $account = TradingAccount::where('login', 5012345)->sole();
        $this->withToken($account->user->createToken('test')->plainTextToken);
        $url = "/api/accounts/{$account->id}/summary?from=2026-11-30&to=2026-11-30";
        $processor = app(TradeEventProcessor::class);
        $processor->process('5012345', json_encode(TradeEvents::open(), JSON_THROW_ON_ERROR));

        config(['database.connections.summary_reader' => [
            ...config('database.connections.pgsql'), 'search_path' => $this->schema,
        ]]);
        DB::transaction(function () use ($processor, $url) {
            $processor->process('5012345', json_encode(TradeEvents::close(), JSON_THROW_ON_ERROR));
            $this->assertSame(1, DB::table('positions')->whereNotNull('closed_at')->count());
            DB::usingConnection('summary_reader', function () use ($url) {
                DB::statement("SET lock_timeout = '1s'");
                $this->get($url)->assertOk()->assertExactJson(['data' => []]);
            });
        });

        DB::usingConnection('summary_reader', function () use ($url) {
            $this->get($url)->assertOk()->assertExactJson(['data' => [
                ['symbol' => 'EURUSD', 'trade_count' => 1, 'total_volume' => '1.50000000', 'realised_profit' => '-12.34000001'],
            ]]);
        });
    }

    public function test_performance_seed_stops_when_the_bridge_commits_between_batches(): void
    {
        config(['database.connections.bridge' => [
            ...config('database.connections.pgsql'), 'search_path' => $this->schema,
        ]]);
        $loaderPid = DB::scalar('SELECT pg_backend_pid()');
        // The deterministic generator assigns ticket 10002 to this login in batch two.
        $close = array_replace(TradeEvents::close(), ['login' => 9100124, 'position_id' => 10002]);
        $betweenBatches = function (int $completed) use ($loaderPid, $close) {
            $this->assertSame(10000, $completed);
            DB::usingConnection('bridge', function () use ($loaderPid, $close) {
                DB::statement("SET lock_timeout = '2s'");
                $this->assertNotSame($loaderPid, DB::scalar('SELECT pg_backend_pid()'));
                $this->assertBenchmarkCloses(10000);
                $result = app(TradeEventProcessor::class)->process((string) $close['login'], json_encode($close, JSON_THROW_ON_ERROR));
                $this->assertSame(TradeEventResult::Deferred, $result);
            });
        };

        $this->assertThrows(
            fn () => app(PerformanceDataset::class)->load(10002, $betweenBatches),
            DomainException::class, 'Bridge events found',
        );
        $this->assertBenchmarkCloses(10000);
        $this->assertDatabaseHas('pending_events', ['event_id' => $close['event_id'], 'position_id' => 10002]);
        $this->assertDatabaseMissing('positions', ['position_id' => 10002]);
    }

    public function test_performance_seed_stops_after_session_loss_and_a_fresh_run_resumes(): void
    {
        // Reconnecting must select this test's schema again, without the old session lock.
        config(['database.connections.pgsql.search_path' => $this->schema]);
        $betweenBatches = function (int $completed) {
            $this->assertSame(10000, $completed);
            $loaderPid = DB::scalar('SELECT pg_backend_pid()');
            DB::purge('pgsql');
            $this->assertSame($this->schema, DB::scalar('SELECT current_schema()'));
            $this->assertNotSame($loaderPid, DB::scalar('SELECT pg_backend_pid()'));
        };

        $this->assertThrows(
            fn () => app(PerformanceDataset::class)->load(10002, $betweenBatches),
            DomainException::class, 'loader session changed',
        );
        $this->assertBenchmarkCloses(10000);
        $lastPosting = DB::table('ledger_entries')->max('id');

        $this->artisan('performance:seed --count=10002')->assertSuccessful();
        $this->assertBenchmarkCloses(10002);
        $this->assertSame([10001, 10002], DB::table('ledger_entries')->where('id', '>', $lastPosting)
            ->orderBy('position_id')->pluck('position_id')->all());
    }

    private function assertBenchmarkCloses(int $count): void
    {
        $this->assertSame($count, DB::table('positions')->whereNotNull('closed_at')->count());
        $this->assertSame($count, DB::table('ledger_entries')->where('type', 'position.closed')->count());
    }

    private function race(array $first, array $second): array
    {
        return $this->runContendingWorkers(
            'process-trades.php',
            fn () => TradingAccount::where('login', 5012345)->lockForUpdate()->firstOrFail(),
            $first,
            $second,
        );
    }
}
