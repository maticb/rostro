<?php

namespace Database\Seeders;

use Closure;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class PerformanceDataset
{
    private const int BATCH_SIZE = 10000;

    /** Return the API account ID of the first high-activity account. */
    public function load(int $target, Closure $progress): int
    {
        // A session lock spans batch commits and is released on disconnect.
        $session = DB::scalar('SELECT pg_backend_pid() WHERE pg_try_advisory_lock(9100000, 1)', [], false);
        if ($session === null) {
            throw new DomainException('Another performance load is running.');
        }

        try {
            $trades = file_get_contents(database_path('seeders/performance-trades.sql'));
            [$completed, $account] = DB::transaction(function () use ($session, $trades) {
                if (! DB::table('trading_accounts')->whereBetween('login', [9100001, 9101000])->exists()) {
                    $this->createAccounts();
                }

                $account = $this->lockAccounts($session);

                return [$this->verify($trades), $account];
            });
            if ($completed > $target) {
                throw new DomainException("Already loaded $completed positions. A smaller target would remove history.");
            }
            if ($completed === $target) {
                return $account;
            }

            while ($completed < $target) {
                $end = min($target, $completed + self::BATCH_SIZE);
                DB::transaction(function () use ($session, $trades, $completed, $end) {
                    $this->lockAccounts($session);
                    $this->insertBatch($trades, $completed + 1, $end);
                });
                $completed = $end;
                $progress($completed);
            }

            DB::transaction(function () use ($session, $trades, $target) {
                $this->lockAccounts($session);
                if ($this->verify($trades) !== $target) {
                    throw new DomainException('Unexpected number of benchmark positions.');
                }
            });

            return $account;
        } finally {
            DB::scalar('SELECT pg_advisory_unlock(9100000, 1)', [], false);
        }
    }

    private function createAccounts(): void
    {
        // Insert the complete namespace atomically. Never adopt an existing user.
        DB::insert(<<<'SQL'
            INSERT INTO users (name, email, password)
            SELECT 'Benchmark ' || login, 'benchmark-' || login || '@example.test', ?
            FROM generate_series(9100001, 9101000) AS series(login)
            SQL, [Hash::make('password')]);
        DB::insert(<<<'SQL'
            INSERT INTO trading_accounts (user_id, login, currency)
            SELECT u.id, series.login, 'USD'
            FROM generate_series(9100001, 9101000) AS series(login)
            JOIN users u ON u.email = 'benchmark-' || series.login || '@example.test'
            SQL);
        DB::insert(<<<'SQL'
            INSERT INTO ledger_entries (account_id, type, amount, occurred_at, comment)
            SELECT id, 'opening_balance', 100000, '2024-12-31 00:00:00+00', 'performance:v1:' || login
            FROM trading_accounts WHERE login BETWEEN 9100001 AND 9101000
            SQL);
    }

    private function lockAccounts(int $session): int
    {
        // Check the immutable opening credit and owner again before each batch.
        $accounts = DB::select(<<<'SQL'
            SELECT a.id FROM trading_accounts a
            JOIN users u ON u.id = a.user_id
            JOIN ledger_entries l ON l.account_id = a.id AND l.type = 'opening_balance'
            WHERE a.login BETWEEN 9100001 AND 9101000 AND a.currency = 'USD'
                AND u.email = 'benchmark-' || a.login || '@example.test'
                AND l.comment = 'performance:v1:' || a.login AND l.amount = 100000
                AND pg_backend_pid() = ?
            ORDER BY a.login FOR UPDATE OF a FOR SHARE OF u
            SQL, [$session]);
        if (count($accounts) !== 1000) {
            throw new DomainException('Benchmark account ownership or loader session changed. Refusing to write.');
        }

        // Check after taking the same account locks as the bridge. A deferred close
        // has a receipt before it has either a position or a ledger entry.
        if (DB::table('processed_events as e')
            ->join('trading_accounts as a', 'a.id', '=', 'e.account_id')
            ->whereBetween('a.login', [9100001, 9101000])->exists()) {
            throw new DomainException('Bridge events found on benchmark accounts. Refusing to mix trade histories.');
        }

        return $accounts[0]->id;
    }

    private function insertBatch(string $trades, int $first, int $last): void
    {
        // Only newly inserted rows can post a balance change. The normal ledger trigger runs.
        $posted = DB::affectingStatement(<<<SQL
            WITH inserted AS (
                INSERT INTO positions (account_id, position_id, symbol, side, volume, open_price,
                                       close_price, profit, opened_at, closed_at)
                $trades
                RETURNING account_id, position_id, profit, closed_at
            )
            INSERT INTO ledger_entries (account_id, position_id, type, amount, occurred_at)
            SELECT account_id, position_id, 'position.closed', profit, closed_at FROM inserted
            SQL, [$first, $last]);
        if ($posted !== $last - $first + 1) {
            throw new DomainException('Incomplete benchmark batch. Rolling it back.');
        }
    }

    private function verify(string $trades): int
    {
        $totals = DB::selectOne(<<<'SQL'
            SELECT COUNT(*) AS positions, COUNT(*) FILTER (WHERE p.closed_at IS NULL) AS open
            FROM positions p JOIN trading_accounts a ON a.id = p.account_id
            WHERE a.login BETWEEN 9100001 AND 9101000
            SQL);
        $mismatch = DB::scalar(<<<'SQL'
            SELECT EXISTS (
                SELECT a.id FROM trading_accounts a JOIN ledger_entries l ON l.account_id = a.id
                WHERE a.login BETWEEN 9100001 AND 9101000
                GROUP BY a.id
                HAVING SUM(l.amount) <> a.balance OR BOOL_OR(l.type = 'balance.adjusted')
            )
            SQL);
        if ($mismatch || $totals->open > 0) {
            throw new DomainException('Unexpected trading activity or balance mismatch on benchmark accounts.');
        }

        // Join on the two unique keys first. Filtering ledger rows before the joins can
        // make PostgreSQL regenerate the entire expected set for each fresh posting.
        $matched = DB::scalar(<<<SQL
            WITH expected AS ($trades)
            SELECT COUNT(*) FILTER (
                WHERE (p.symbol, p.side, p.volume, p.open_price, p.close_price, p.profit, p.opened_at, p.closed_at)
                    = (e.symbol, e.side, e.volume, e.open_price, e.close_price, e.profit, e.opened_at, e.closed_at)
                    AND l.type = 'position.closed' AND l.event_id IS NULL
                    AND l.amount = e.profit AND l.occurred_at = e.closed_at
            )
            FROM expected e
            LEFT JOIN positions p USING (account_id, position_id)
            LEFT JOIN ledger_entries l USING (account_id, position_id)
            SQL, [1, $totals->positions]);
        if ($matched !== $totals->positions) {
            throw new DomainException('Existing positions or ledger entries do not match the benchmark dataset.');
        }

        return $matched;
    }
}
