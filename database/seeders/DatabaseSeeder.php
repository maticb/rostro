<?php

namespace Database\Seeders;

use App\Models\TradingAccount;
use App\Models\User;
use App\Support\DemoEnvironment;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        if (! DemoEnvironment::enabled()) {
            return;
        }

        DB::transaction(function () {
            $alice = User::firstOrCreate(['email' => 'alice@example.test'], ['name' => 'Alice', 'password' => 'password']);
            $bob = User::firstOrCreate(['email' => 'bob@example.test'], ['name' => 'Bob', 'password' => 'password']);

            $primary = $this->account($alice, 5012345, 'USD', '10000');
            $this->account($alice, 5012346, 'EUR', '2500');
            $other = $this->account($bob, 5012347, 'USD', '5000');

            // Reserve 99887766 for Appendix A1. Never renumber or add fixtures on an existing account.
            if ($primary->wasRecentlyCreated) {
                $primary->positions()->create([
                    'position_id' => 99887765, 'symbol' => 'EURUSD', 'side' => 'buy', 'volume' => '1.50',
                    'open_price' => '1.08432', 'opened_at' => '2026-11-30T09:15:02.123Z',
                    'comment' => 'Entry <limit> & review',
                ]);
                $primary->positions()->create([
                    'position_id' => 99887767, 'symbol' => 'XAUUSD', 'side' => 'sell', 'volume' => '0.25',
                    'open_price' => '2651.55', 'opened_at' => '2026-11-30T09:20:00Z',
                ]);
            }

            if ($other->wasRecentlyCreated) {
                $other->positions()->create([
                    'position_id' => 99887765, 'symbol' => 'EURUSD', 'side' => 'sell', 'volume' => '0.75',
                    'open_price' => '1.08510', 'opened_at' => '2026-11-30T09:30:00Z',
                    'comment' => 'Bob demo entry',
                ]);
            }
        });
    }

    private function account(User $user, int $login, string $currency, string $balance): TradingAccount
    {
        $account = $user->tradingAccounts()->firstOrCreate(['login' => $login], compact('currency'));

        if ($account->wasRecentlyCreated) {
            $account->ledgerEntries()->create([
                'type' => 'opening_balance',
                'amount' => $balance,
                'occurred_at' => '2026-11-29T00:00:00Z',
            ]);
        }

        return $account;
    }
}
