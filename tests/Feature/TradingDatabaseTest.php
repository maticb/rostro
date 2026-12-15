<?php

namespace Tests\Feature;

use App\Models\TradingAccount;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

class TradingDatabaseTest extends TradingTestCase
{
    public static function unsafeEnvironments(): iterable
    {
        yield 'production configuration and local runtime' => ['production', 'local'];
        yield 'production configuration and testing runtime' => ['production', 'testing'];
        yield 'testing configuration and production runtime' => ['testing', 'production'];
    }

    #[DataProvider('unsafeEnvironments')]
    public function test_demo_seeding_requires_both_environments_to_be_safe(string $configured, string $runtime): void
    {
        config(['app.env' => $configured]);
        $this->app->detectEnvironment(fn () => $runtime);
        DB::connection()->enableQueryLog();
        DB::connection()->flushQueryLog();

        (new DatabaseSeeder)->run();

        $this->assertSame([], DB::connection()->getQueryLog());
    }

    public function test_reseeding_an_older_volume_preserves_existing_tickets_without_adding_fixtures(): void
    {
        $this->primary->positions()->where('position_id', 99887765)->update(['position_id' => 99887766]);
        $this->seed();
        $this->assertSame([99887766, 99887767], $this->primary->positions()->orderBy('position_id')->pluck('position_id')->all());
    }

    public function test_reseeding_preserves_a_close_balance_and_token(): void
    {
        $token = $this->primary->user->createToken('test')->plainTextToken;
        $position = $this->primary->positions()->where('position_id', 99887765)->firstOrFail();
        $position->update([
            'closed_at' => '2026-12-01', 'close_price' => '1.08431', 'profit' => '-1.50',
        ]);
        $this->primary->ledgerEntries()->create([
            'type' => 'position.closed', 'position_id' => $position->position_id,
            'amount' => '-1.50', 'occurred_at' => $position->closed_at,
        ]);
        $this->assertSame('9998.50000000', $this->primary->refresh()->balance);

        $this->seed();
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseCount('trading_accounts', 3);
        $this->assertDatabaseCount('positions', 3);
        $this->assertDatabaseCount('ledger_entries', 4);
        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->assertNotNull($position->refresh()->closed_at);
        $this->withToken($token)->get("/api/accounts/{$this->primary->id}")
            ->assertOk()->assertJsonPath('data.balance', '9998.50000000');

        foreach (TradingAccount::all() as $account) {
            $this->assertSame(1, $account->ledgerEntries()->where('type', 'opening_balance')->count());
            $this->assertSame($account->balance, $account->ledgerEntries()->sum('amount'));
        }
    }

    public static function invalidChanges(): array
    {
        return [
            'duplicate login' => ['UPDATE trading_accounts SET login = 5012345 WHERE login = 5012346', '23505'],
            'duplicate position within account' => ['UPDATE positions SET position_id = 99887765 WHERE position_id = 99887767', '23505'],
            'duplicate opening' => ['INSERT INTO ledger_entries(account_id,type,amount,occurred_at) SELECT account_id,type,amount,occurred_at FROM ledger_entries', '23505'],
            'currency' => ["UPDATE trading_accounts SET currency = 'us'", '23514'],
            'funded currency change' => ["UPDATE trading_accounts SET currency = 'EUR' WHERE login = 5012345", '23514'],
            'direct balance change' => ['UPDATE trading_accounts SET balance = 1', '23514'],
            'nonzero initial balance' => ["INSERT INTO trading_accounts (user_id,login,currency,balance) SELECT id, 123, 'EUR', 10 FROM users LIMIT 1", '23514'],
            'invalid login' => ['UPDATE trading_accounts SET login = -1 WHERE login = 5012345', '23514'],
            'non-finite balance' => ["UPDATE trading_accounts SET balance = 'NaN'", '23514'],
            'zero volume' => ['UPDATE positions SET volume = 0', '23514'],
            'side' => ["UPDATE positions SET side = 'hold'", '23514'],
            'missing close price' => ['UPDATE positions SET closed_at = opened_at', '23514'],
            'close before open' => ["UPDATE positions SET closed_at = opened_at - interval '1 second', close_price = 1", '23514'],
            'account deletion' => ['DELETE FROM trading_accounts WHERE login = 5012345', '23503'],
            'ledger update' => ['UPDATE ledger_entries SET amount = 0', 'P0001'],
            'ledger delete' => ['DELETE FROM ledger_entries', 'P0001'],
            'ledger truncate' => ['TRUNCATE ledger_entries', 'P0001'],
        ];
    }

    #[DataProvider('invalidChanges')]
    public function test_database_rejects_invalid_writes(string $sql, string $state): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionCode($state);
        DB::statement($sql);
    }
}
