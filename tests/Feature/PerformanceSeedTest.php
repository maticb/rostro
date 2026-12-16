<?php

namespace Tests\Feature;

use App\Models\TradingAccount;
use App\Models\User;
use App\Services\Kafka\KafkaPublisher;
use App\Services\Trades\TradeEventProcessor;
use App\Services\Trades\TradeEventResult;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Tests\Support\TradeEvents;

class PerformanceSeedTest extends TradingTestCase
{
    public function test_it_generates_exact_closed_trades_with_matching_ledger_and_an_accessible_summary(): void
    {
        $this->mock(KafkaPublisher::class)->shouldNotReceive('publish');
        $this->artisan('performance:seed --count=3000')->assertSuccessful();

        $this->assertDatabaseCount('users', 1002);
        $this->assertDatabaseCount('trading_accounts', 1003);
        $this->assertDatabaseCount('ledger_entries', 4003);
        $this->assertDatabaseCount('processed_events', 0);
        $this->assertSame(3, DB::table('positions')->whereNull('closed_at')->count());
        $this->assertSame('10000.00000000', $this->primary->refresh()->balance);
        $this->assertSame(2, $this->primary->positions()->count());
        $this->assertSame(1, $this->primary->ledgerEntries()->count());

        $stats = DB::selectOne(<<<'SQL'
            SELECT COUNT(*) AS trades, COUNT(DISTINCT p.account_id) AS accounts,
                   COUNT(DISTINCT symbol) AS symbols, MIN(profit) < 0 AND MAX(profit) > 0 AS signed,
                   BOOL_AND(p.closed_at >= '2025-01-01 00:00:00Z' AND p.closed_at < '2026-01-01 00:00:00Z'
                       AND p.opened_at < p.closed_at AND p.profit = l.amount AND p.closed_at = l.occurred_at
                       AND l.event_id IS NULL) AS valid
            FROM positions p JOIN ledger_entries l USING (account_id, position_id)
            WHERE l.type = 'position.closed'
            SQL);
        $this->assertSame([3000, 1000, 20, true, true], array_values((array) $stats));
        $this->assertSame(0, DB::scalar(<<<'SQL'
            SELECT COUNT(*) FROM trading_accounts a JOIN (
                SELECT account_id, SUM(amount) AS total FROM ledger_entries GROUP BY account_id
            ) l ON l.account_id = a.id WHERE l.total <> a.balance
            SQL));

        $login = $this->postJson('/api/login', ['email' => 'benchmark-9100001@example.test', 'password' => 'password'])
            ->assertOk()->json('data');
        $this->assertCount(1, $login['accounts']);
        $account = TradingAccount::where('login', 9100001)->sole();
        $this->assertSame($account->id, $login['accounts'][0]['id']);
        // The first gold short loses 1.50 per unit on 0.31 lots of 100 units.
        $this->assertDatabaseHas('positions', [
            'account_id' => $account->id, 'position_id' => 1, 'symbol' => 'XAUUSD', 'side' => 'sell',
            'volume' => '0.31', 'open_price' => '2651.87', 'close_price' => '2653.37', 'profit' => '-46.50',
            'closed_at' => '2025-05-27T19:58:55Z',
        ]);
        $this->withToken($login['token']);
        $rows = $this->getJson("/api/accounts/{$account->id}/summary?from=2025-01-01&to=2025-12-31")->assertOk()->json('data');
        $this->assertSame($account->positions()->count(), array_sum(array_column($rows, 'trade_count')));
        $this->getJson("/api/accounts/{$this->primary->id}")->assertNotFound();
    }

    public function test_count_is_a_target_and_retries_only_append_new_trades(): void
    {
        $this->artisan('performance:seed --count=12')->assertSuccessful();
        $before = DB::table('positions')->whereNotNull('closed_at')->orderBy('position_id')->get()->toJson();
        $balances = DB::table('trading_accounts')->orderBy('id')->pluck('balance')->all();
        $this->artisan('performance:seed --count=12')->assertSuccessful();
        $this->artisan('performance:seed --count=11')->assertFailed();
        $this->assertSame($balances, DB::table('trading_accounts')->orderBy('id')->pluck('balance')->all());
        $this->assertDatabaseCount('ledger_entries', 1015);
        $this->artisan('performance:seed --count=40')->assertSuccessful();
        $this->assertSame($before, DB::table('positions')->whereNotNull('closed_at')->orderBy('position_id')->limit(12)->get()->toJson());
        $this->assertSame(40, DB::table('positions')->whereNotNull('closed_at')->count());
        $this->assertDatabaseCount('ledger_entries', 1043);
    }

    public function test_rejects_bad_counts_and_non_demo_environments_before_writes(): void
    {
        foreach (['0', '-1', '1e6', '01', '3.2', '2147483648', ''] as $value) {
            $this->artisan('performance:seed', ['--count' => $value])->assertExitCode(Command::INVALID);
        }
        foreach ([['testing', 'production'], ['production', 'local'], ['production', 'testing']] as [$configured, $runtime]) {
            config(['app.env' => $configured]);
            $this->app->detectEnvironment(fn () => $runtime);
            $this->artisan('performance:seed --count=1')->assertFailed();
        }
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseCount('ledger_entries', 3);
    }

    public function test_existing_login_or_email_cannot_be_adopted(): void
    {
        $user = User::factory()->create(['email' => 'benchmark-9100001@example.test']);
        $this->artisan('performance:seed --count=1')->assertFailed();
        $this->assertDatabaseCount('users', 3);
        $this->assertDatabaseCount('trading_accounts', 3);
        $user->update(['email' => 'client@example.test']);
        $user->tradingAccounts()->create(['login' => 9100001, 'currency' => 'USD']);
        $this->artisan('performance:seed --count=1')->assertFailed();
        $this->assertDatabaseCount('users', 3);
        $this->assertDatabaseCount('trading_accounts', 4);
        $this->assertDatabaseCount('ledger_entries', 3);
    }

    public function test_inconsistent_existing_data_prevents_extension(): void
    {
        $this->artisan('performance:seed --count=10')->assertSuccessful();
        DB::table('positions')->where('position_id', 4)->update(['volume' => '10.12345678']);
        $this->artisan('performance:seed --count=20')->assertFailed();
        $this->assertDatabaseCount('ledger_entries', 1013);
        $this->assertSame(10, DB::table('positions')->whereNotNull('closed_at')->count());
    }

    public function test_loader_preserves_unexpected_financial_activity_and_stops(): void
    {
        $this->artisan('performance:seed --count=1')->assertSuccessful();
        $account = TradingAccount::where('login', 9100001)->sole();
        $account->ledgerEntries()->create(['type' => 'balance.adjusted', 'amount' => '0.01', 'occurred_at' => now()]);

        $this->artisan('performance:seed --count=2')->assertFailed();
        $this->assertSame('99953.51000000', $account->refresh()->balance);
        $this->assertSame($account->balance, $account->ledgerEntries()->sum('amount'));
        $this->assertSame(1, DB::table('positions')->whereNotNull('closed_at')->count());
    }

    public function test_a_pending_bridge_close_cannot_be_overwritten_by_the_next_fixture_ticket(): void
    {
        $this->artisan('performance:seed --count=1')->assertSuccessful();
        $event = array_replace(TradeEvents::close(), ['login' => 9100002, 'position_id' => 2]);
        $result = app(TradeEventProcessor::class)->process('9100002', json_encode($event, JSON_THROW_ON_ERROR));
        $this->assertSame(TradeEventResult::Deferred, $result);

        $this->artisan('performance:seed --count=2')->assertFailed();
        $this->assertDatabaseHas('pending_events', ['event_id' => $event['event_id']]);
        $this->assertDatabaseMissing('positions', ['position_id' => 2]);
        $this->assertSame('100000.00000000', TradingAccount::where('login', 9100002)->sole()->balance);
    }

    public function test_a_failed_posting_rolls_back_its_batch_and_the_next_run_resumes(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION pg_temp.fail_posting() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'injected posting failure';
            END;
            $$;
            CREATE TRIGGER fail_posting BEFORE INSERT ON ledger_entries
                FOR EACH ROW WHEN (NEW.position_id = 10002)
                EXECUTE FUNCTION pg_temp.fail_posting();
            SQL);
        $this->artisan('performance:seed --count=10003')
            ->doesntExpectOutputToContain('injected posting failure')->assertFailed();
        $this->assertSame(10000, DB::table('positions')->whereNotNull('closed_at')->count());
        $this->assertSame(10000, DB::table('ledger_entries')->where('type', 'position.closed')->count());

        DB::statement('DROP TRIGGER fail_posting ON ledger_entries');
        $this->artisan('performance:seed --count=10003')->assertSuccessful();
        $this->assertSame(10003, DB::table('positions')->whereNotNull('closed_at')->count());
        $this->assertSame(10003, DB::table('ledger_entries')->where('type', 'position.closed')->count());
    }

    public function test_only_one_loader_can_run_at_a_time(): void
    {
        config(['database.connections.competitor' => config('database.connections.pgsql')]);
        DB::connection('competitor')->transaction(function ($other) {
            $other->statement('SELECT pg_advisory_xact_lock(9100000, 1)');
            $this->artisan('performance:seed --count=1')->assertFailed();
            $this->assertDatabaseCount('users', 2);
        });
        $this->artisan('performance:seed --count=1')->assertSuccessful();
    }
}
