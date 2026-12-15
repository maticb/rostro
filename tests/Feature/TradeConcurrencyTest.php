<?php

namespace Tests\Feature;

use App\Models\TradingAccount;
use App\Services\Trades\TradeEventProcessor;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\TradeEvents;
use Tests\TestCase;

class TradeConcurrencyTest extends TestCase
{
    private string $schema;

    protected function setUp(): void
    {
        parent::setUp();

        // Other connections need committed fixtures. Isolate them from the transactional suite.
        $this->assertSame('rostro_testing', DB::scalar('SELECT current_database()'));
        $this->schema = 'trade_test_'.bin2hex(random_bytes(6));
        DB::statement("CREATE SCHEMA {$this->schema}");
        $this->beforeApplicationDestroyed(function () {
            DB::statement('RESET search_path');
            DB::statement("DROP SCHEMA {$this->schema} CASCADE");
        });
        DB::statement("SET search_path TO {$this->schema}");
        $this->artisan('migrate')->assertSuccessful();
        $this->seed();
    }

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

    private function race(array $first, array $second): array
    {
        $workers = [];
        try {
            foreach ([$first, $second] as $events) {
                $workers[] = new Process(
                    [PHP_BINARY, base_path('tests/Support/process-trades.php'), $this->schema],
                    base_path(),
                    ['APP_ENV' => 'testing', 'DB_DATABASE' => 'rostro_testing', 'DB_URL' => '', 'BROADCAST_CONNECTION' => 'null'],
                    json_encode($events, JSON_THROW_ON_ERROR),
                    20,
                );
            }

            DB::transaction(function () use ($workers) {
                TradingAccount::where('login', 5012345)->lockForUpdate()->firstOrFail();
                foreach ($workers as $worker) {
                    $worker->start();
                }

                $pids = [];
                foreach ($workers as $worker) {
                    $ready = $worker->waitUntil(fn ($type, $line) => $type === Process::OUT && ctype_digit(trim($line)));
                    $this->assertTrue($ready, $worker->getErrorOutput());
                    $pids[] = (int) $worker->getOutput();
                }

                $deadline = microtime(true) + 5;
                do {
                    $blocked = DB::scalar('SELECT count(DISTINCT pid) FROM pg_locks WHERE NOT granted AND pid IN (?, ?)', $pids);
                    if ($blocked === 2) {
                        break;
                    }
                    usleep(10000);
                } while (microtime(true) < $deadline);
                $this->assertSame(2, $blocked, 'Both writers must contend for the account before release');
            });

            $results = [];
            foreach ($workers as $worker) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
                $lines = explode(PHP_EOL, trim($worker->getOutput()));
                $results[] = array_slice($lines, 1);
            }

            return $results;
        } finally {
            foreach ($workers as $worker) {
                $worker->stop();
            }
        }
    }
}
