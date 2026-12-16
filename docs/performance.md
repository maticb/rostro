# Account summary performance

## Summary query plans

For the busy account's November report the median query time fell from
**19.229 ms to 0.821 ms**. The authenticated request went from 42.739 ms
to 20.089 ms. All 20 symbol rows matched, including the exact lot and
profit totals for 3,845 closed positions.

### Query and index choice

[AccountController](../app/Http/Controllers/AccountController.php) runs this
aggregate after authorisation. The parameters are the account ID and two UTC
midnights. The upper bound is the day after the inclusive API end date.

```sql
SELECT symbol, COUNT(*) AS trade_count, SUM(volume) AS total_volume,
       SUM(profit) AS realised_profit
FROM positions
WHERE account_id = $1 AND account_id IS NOT NULL
  AND closed_at IS NOT NULL
  AND closed_at >= $2 AND closed_at < $3
GROUP BY symbol
ORDER BY symbol ASC;
```

The relationship supplies the account predicate. The [schema](../database/migrations/2026_12_15_134000_create_trading_tables.php)
stores `closed_at` as `timestamptz`, `volume` as `numeric(18,8)` and
`profit` as `numeric(24,8)`. PostgreSQL sums the decimals directly. The
existing unique key on `(account_id, position_id)` can locate an account's
trades but has no close time. The `positions_open` index excludes all closes.

The [migration](../database/migrations/2026_12_16_093800_index_closed_position_summaries.php) adds one B-tree.

```sql
CREATE INDEX positions_summary ON positions (account_id, closed_at)
    INCLUDE (symbol, volume, profit)
    WHERE closed_at IS NOT NULL;
```

Equality on the first key and a range on the second locate the report window.
The partial predicate keeps open positions out of the index. The three
included columns supply the grouping key and both sums without widening
the search key. Grouping and sorting 20 symbols was cheap. Reading all the
account's trades to find the required dates was the expensive part.

### Measurements

The benchmark ran on PostgreSQL 16.13 in Compose with 128 MiB shared buffers,
4 MiB work memory and default planner settings. All three layouts used the
same [million closes](#measured-dataset) and three open demo positions.
After one `VACUUM (ANALYZE) positions`, the tests measured the existing
indexes, then each candidate separately on the unchanged table. The narrow
candidate omitted only the `INCLUDE` clause.

Each timing is the median in milliseconds of 11 runs after two warm-ups.
SQL uses the execution time from `EXPLAIN (ANALYZE, BUFFERS)`. HTTP measures
separate sequential requests to the local Laravel server through receipt of
the JSON body, including token authentication and excluding login. These are
warm, single-client measurements. All dates are in 2025 UTC.

| Login and window | Trades | SQL before | SQL narrow | SQL covering | HTTP before | HTTP narrow | HTTP covering |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 9100500 · November | 63 | 1.021 | 0.305 | 0.171 | 19.912 | 21.382 | 17.170 |
| 9100001 · 17 November | 207 | 18.125 | 0.477 | 0.197 | 41.571 | 18.664 | 17.220 |
| 9100001 · November | 3,845 | 19.229 | 4.230 | 0.821 | 42.739 | 27.487 | 20.089 |
| 9100001 · Full year | 51,465 | 25.201 | 29.299 | 9.052 | 46.585 | 47.045 | 28.365 |

All four reports matched across the three layouts. Every API row also matched
an independent query that filtered close postings by ledger timestamp and
summed their amounts, joining positions for symbol and volume.

### November plans for login 9100001

The account ID was 4 on this deployment. Each plan below is the actual run
at the median SQL time. Shared hits count accesses to cached buffers.
The baseline read 51,465 index entries and discarded 47,620 rows after
visiting the heap. The narrow index found the correct range but still needed
3,392 heap blocks for the symbol and totals. For the full year PostgreSQL
chose the original account and ticket index even with the narrow index present.
The covering index reduced the November query from 14,361 to 31 shared hits
and required zero heap fetches on this vacuumed table.

<details>
<summary>Before · existing indexes (19.229 ms)</summary>

```text
Sort  (cost=16946.45..16946.50 rows=20 width=78) (actual time=19.016..19.018 rows=20 loops=1)
  Sort Key: symbol
  Sort Method: quicksort  Memory: 26kB
  Buffers: shared hit=14361
  ->  HashAggregate  (cost=16945.72..16946.02 rows=20 width=78) (actual time=18.993..18.999 rows=20 loops=1)
        Group Key: symbol
        Batches: 1  Memory Usage: 32kB
        Buffers: shared hit=14361
        ->  Bitmap Heap Scan on positions  (cost=1499.80..16903.88 rows=4184 width=17) (actual time=3.469..18.469 rows=3845 loops=1)
              Recheck Cond: ((account_id IS NOT NULL) AND (account_id = 4))
              Filter: ((closed_at IS NOT NULL) AND (closed_at >= '2025-11-01 00:00:00+00'::timestamp with time zone) AND (closed_at < '2025-12-01 00:00:00+00'::timestamp with time zone))
              Rows Removed by Filter: 47620
              Heap Blocks: exact=14161
              Buffers: shared hit=14361
              ->  Bitmap Index Scan on positions_account_id_position_id_key  (cost=0.00..1498.75 rows=49833 width=0) (actual time=2.280..2.281 rows=51465 loops=1)
                    Index Cond: ((account_id IS NOT NULL) AND (account_id = 4))
                    Buffers: shared hit=200
Planning Time: 0.111 ms
Execution Time: 19.229 ms
```

</details>

<details>
<summary>Alternative · narrow partial index (4.230 ms)</summary>

```text
Sort  (cost=9374.18..9374.23 rows=20 width=78) (actual time=4.079..4.081 rows=20 loops=1)
  Sort Key: symbol
  Sort Method: quicksort  Memory: 26kB
  Buffers: shared hit=3410
  ->  HashAggregate  (cost=9373.44..9373.74 rows=20 width=78) (actual time=4.055..4.060 rows=20 loops=1)
        Group Key: symbol
        Batches: 1  Memory Usage: 32kB
        Buffers: shared hit=3410
        ->  Bitmap Heap Scan on positions  (cost=132.23..9331.60 rows=4184 width=17) (actual time=0.519..3.435 rows=3845 loops=1)
              Recheck Cond: ((account_id IS NOT NULL) AND (account_id = 4) AND (closed_at >= '2025-11-01 00:00:00+00'::timestamp with time zone) AND (closed_at < '2025-12-01 00:00:00+00'::timestamp with time zone))
              Heap Blocks: exact=3392
              Buffers: shared hit=3410
              ->  Bitmap Index Scan on positions_closed_at  (cost=0.00..131.19 rows=4184 width=0) (actual time=0.306..0.307 rows=3845 loops=1)
                    Index Cond: ((account_id IS NOT NULL) AND (account_id = 4) AND (closed_at >= '2025-11-01 00:00:00+00'::timestamp with time zone) AND (closed_at < '2025-12-01 00:00:00+00'::timestamp with time zone))
                    Buffers: shared hit=18
Planning Time: 0.118 ms
Execution Time: 4.230 ms
```

</details>

<details>
<summary>After · covering partial index (0.821 ms)</summary>

```text
Sort  (cost=267.60..267.65 rows=20 width=78) (actual time=0.720..0.721 rows=20 loops=1)
  Sort Key: symbol
  Sort Method: quicksort  Memory: 26kB
  Buffers: shared hit=31
  ->  HashAggregate  (cost=266.87..267.17 rows=20 width=78) (actual time=0.699..0.703 rows=20 loops=1)
        Group Key: symbol
        Batches: 1  Memory Usage: 32kB
        Buffers: shared hit=31
        ->  Index Only Scan using positions_summary on positions  (cost=0.42..225.03 rows=4184 width=17) (actual time=0.027..0.241 rows=3845 loops=1)
              Index Cond: ((account_id IS NOT NULL) AND (account_id = 4) AND (closed_at >= '2025-11-01 00:00:00+00'::timestamp with time zone) AND (closed_at < '2025-12-01 00:00:00+00'::timestamp with time zone))
              Heap Fetches: 0
              Buffers: shared hit=31
Planning Time: 0.116 ms
Execution Time: 0.821 ms
```

</details>

### Storage, writes and deployment

Built after loading, the narrow index used 30.1 MiB and the covering index
55.5 MiB (`pg_relation_size`). The extra space paid off for the busy monthly
and annual reports. On a fresh checkout the migration runs **before** the load.
Incremental inserts left a larger covering index at 73.2 MiB. That deployment
used 247 MiB for positions including indexes and 477 MiB for the database.
Its busy November query took 0.775 ms at the median after vacuuming.

The write test used three copies of the baseline database, each with 18,000
additional open positions from tickets 1000001–1018000. Each timed statement closed
2,000 positions and posted the corresponding ledger entries with the normal
balance trigger. The test rotated the layout order across nine batches and
discarded the first two per layout. With `EXPLAIN (ANALYZE, BUFFERS, WAL, TIMING OFF, FORMAT JSON)`
the median execution times were 139.0 ms before, 154.6 ms narrow and 157.0 ms
covering. The covering index added about 13% in this bulk write test.
Individual runs varied. This measures database work only, excluding Kafka and
network latency. All 18,000 postings and all account balances reconciled.

<details>
<summary>Bulk close and ledger statement used for the write measurement</summary>

Use disposable copies only. `EXPLAIN ANALYZE` executes the writes. For each
layout, materialise the [generator](../database/seeders/performance-trades.sql)
as a table named `incoming` with its two placeholders set to 1000001 and
1018000. Create a unique index on `incoming(position_id)` and run
`ANALYZE incoming`. Prepare the opens once per copy outside the timed section.

```sql
INSERT INTO positions (account_id, position_id, symbol, side, volume, open_price, opened_at)
SELECT account_id, position_id, symbol, side, volume, open_price, opened_at
FROM incoming ORDER BY position_id;
```

For each of the nine committed statements, set the psql variables `first` and
`last` to an inclusive 2,000-ticket range. Start with `1000001` and `1002000`,
then advance both by 2,000. Use the same ranges in each copy.

```sql
EXPLAIN (ANALYZE, BUFFERS, WAL, TIMING OFF, FORMAT JSON)
WITH closed AS (
    UPDATE positions p
    SET close_price = t.close_price, profit = t.profit, closed_at = t.closed_at
    FROM incoming t
    WHERE t.position_id BETWEEN :first AND :last
      AND p.account_id = t.account_id AND p.position_id = t.position_id
      AND p.closed_at IS NULL
    RETURNING p.account_id, p.position_id, p.profit, p.closed_at
)
INSERT INTO ledger_entries (account_id, position_id, type, amount, occurred_at)
SELECT account_id, position_id, 'position.closed', profit, closed_at FROM closed;
```

</details>

An index-only scan still checks the heap when PostgreSQL cannot establish row
visibility from the visibility map. Immediately after the closes, the busy
annual report on 52,391 trades needed 7,057 heap fetches and took 12.109 ms.
After `VACUUM positions` it needed zero and took 8.801 ms. Monitor autovacuum
and write latency as activity grows.

The demo migration uses transactional `CREATE INDEX`, which blocks writers
during the build. For a populated live service, plan a maintenance window
or use `CREATE INDEX CONCURRENTLY` outside a transaction with a check for
an invalid index after an interrupted build.

### Reproduce the comparison

Run this Bash example at the repository root with Git history including
`f547dc5e7fe5` (the loader before the index migration), Docker Compose, curl
and Python 3. It boots a separate project on a random port and removes that
project's volumes on exit. The temporary source directory is printed for cleanup.
On Linux, if your non-root user has a UID other than 1000, export `APP_UID`
with that UID so the app can write to the temporary checkout.

The script logs in once and uses the returned account ID for SQL and HTTP.
Each index change commits in the disposable database so Laravel can see it.
A new PostgreSQL connection lists the active indexes before each measurement.
Every HTTP response must match the first baseline response byte for byte.

<details>
<summary>Compare all three SQL plans and authenticated HTTP responses</summary>

```bash
(
  set -euo pipefail
  login=9100001 from=2025-11-01 to=2025-11-30
  demo=$(mktemp -d /tmp/rostro-plans-XXXXXXXX)
  git archive f547dc5e7fe5 | tar -xf - -C "$demo"
  cd "$demo"
  unset COMPOSE_FILE COMPOSE_ENV_FILES DB_DATABASE DB_USERNAME DB_PASSWORD
  project=$(basename "$demo" | tr '[:upper:]' '[:lower:]')
  [[ $project =~ ^rostro-plans-[a-z0-9]{8}$ ]] || exit 1
  export COMPOSE_PROJECT_NAME="$project" APP_PORT=0
  docker compose config -q
  echo "Disposable checkout: $demo ($COMPOSE_PROJECT_NAME)"
  trap 'docker compose down -v --rmi local' EXIT
  docker compose up -d --wait
  docker compose exec -T app php artisan performance:seed

  api="http://$(docker compose port app 8000)/api"
  session=$(curl -fsS "$api/login" -H 'Content-Type: application/json' \
    -d "{\"email\":\"benchmark-$login@example.test\",\"password\":\"password\"}")
  read -r id token < <(python3 -c 'import json,sys
d=json.load(sys.stdin)["data"]
print(d["accounts"][0]["id"], d["token"])' <<< "$session")

  sql() { docker compose exec -T postgres psql -XqAt -U rostro -d rostro -v ON_ERROR_STOP=1 "$@"; }
  sql -c 'VACUUM (ANALYZE) positions'
  for variant in baseline narrow covering; do
    echo "$variant"
    case "$variant" in
      narrow)
        sql -c 'CREATE INDEX positions_closed_at ON positions (account_id, closed_at)
                WHERE closed_at IS NOT NULL' ;;
      covering)
        sql -c 'DROP INDEX positions_closed_at' \
            -c 'CREATE INDEX positions_summary ON positions (account_id, closed_at)
                INCLUDE (symbol, volume, profit) WHERE closed_at IS NOT NULL' ;;
    esac
    sql -v account="$id" -v start_utc="${from}T00:00:00Z" -v last_day="$to" <<'SQL'
SELECT indexname FROM pg_indexes WHERE schemaname = 'public' AND tablename = 'positions';
SELECT (:'last_day'::date + 1)::text || 'T00:00:00Z' AS end_utc \gset
EXPLAIN (ANALYZE, BUFFERS)
SELECT symbol, COUNT(*) AS trade_count, SUM(volume) AS total_volume,
       SUM(profit) AS realised_profit
FROM positions
WHERE account_id = :'account' AND account_id IS NOT NULL
  AND closed_at IS NOT NULL
  AND closed_at >= :'start_utc' AND closed_at < :'end_utc'
GROUP BY symbol
ORDER BY symbol ASC
\watch i=0.05 c=13
SQL
    for ((i=1; i<=13; i++)); do
      printf 'Authorization: Bearer %s\n' "$token" |
        curl -fsS -H @- "$api/accounts/$id/summary?from=$from&to=$to" \
          -o result.json -w 'HTTP seconds: %{time_total}\n'
      if [[ $variant == baseline && $i == 1 ]]; then cp result.json expected.json; fi
      cmp expected.json result.json
    done
  done
)
```

</details>

For each layout discard the first two SQL execution times and the first two
HTTP times. Take the median of the remaining 11 in each series. PostgreSQL
prints milliseconds and curl prints seconds, so multiply the latter by 1,000
to compare with the table. To try the other windows, change `login`, `from`
and `to` at the top. Both dates are inclusive. Hardware, statistics and
concurrent activity can change the results.

## Benchmark data

Run the [optional loader](../README.md#load-a-million-closed-positions) after
Compose starts. The default target is 1,000,000 closed positions. Each run
uses the same 1,000 synthetic accounts, one per user, with logins 9100001
through 9101000. The regular demo accounts and trade simulator use separate
logins. The database assigns API IDs, so retrieve them at login.

The [generator](../database/seeders/performance-trades.sql) uses PostgreSQL
`generate_series` and derives repeatable sample values from the ticket number.
The first 1,000 tickets cover all accounts. For subsequent tickets, about a
quarter of the traffic is directed to five busy accounts. The remainder is
spread across all 1,000. EURUSD, GBPUSD and XAUUSD are weighted more heavily
than the other 17 instruments.

Closes span weekdays in 2025, from 15:00 to just before 21:00 UTC. Holding
times range from one second to one hour. Prices, ticks and contract sizes
are synthetic. This fixture assumes USD-quoted instruments on USD accounts,
with no conversion, fees or swaps. It uses exact decimal arithmetic for
`(close price - open price) × signed side × contract units × lots`, where
the side multiplier is 1 for a buy and -1 for a sell.

### Safe retries

Each account starts with a USD 100,000 opening credit. The loader inserts
positions in transactions of up to 10,000 and derives the matching ledger
entries from the inserted rows. The normal ledger trigger updates balances.
This historical import sends no Kafka events and creates no processing receipts.

A PostgreSQL session advisory lock admits one loader at a time. Each batch
checks the reserved logins, owners, currencies and marked opening credits.
The loader holds the same account locks as the trade processor while checking
for bridge events, including pending closes that have no position yet.
Before resuming and at completion the loader compares the complete ticket
sequence with regenerated trades, verifies the close postings and reconciles
the account balances. A conflicting identity or changed history stops the
load. Use a separate demo database if those logins are already in use.

### Measured dataset

On the original PostgreSQL 16.13 schema the first load took 91.8 s including
verification. A second run verified the same target in 4.9 s with no additional
postings. A separate fresh run with the summary index already installed took
96.0 s and verified again in 4.3 s. Both deployments used the ledger triggers.

| Metric | Observed value |
| --- | ---: |
| Closed positions | 1,000,000 |
| Benchmark ledger entries, including opening credits | 1,001,000 |
| Accounts / symbols / distinct UTC close dates | 1,000 / 20 / 261 |
| Trades per busy account | 50,195–51,465 |
| Trades per other account | 659–849 |
| Profitable / losing / flat | 497,793 / 498,273 / 3,934 |
| Total volume (lots) | 456,844.14000000 |
| Net realised profit (USD) | 21,916.86000000 |

Before adding the summary index the database used 405 MiB after loading, including the
original demo data. The positions table used 174 MiB and the ledger 208 MiB
including indexes, measured with `pg_total_relation_size`. Allow additional
space for temporary files and WAL during loading. Timing and storage vary by
machine and database maintenance activity.

For `from=2025-11-01&to=2025-11-30`, login `9100001` returned 3,845 trades
across 20 symbols. Its EURUSD row had 597 closes, 274.00000000 lots and
2,421.72000000 USD realised profit. Login `9100500` returned 63 trades across
18 symbols, including 11 EURUSD closes. The dates and logins are repeatable
inputs for comparing query plans.

## Reports during trade closes

On an isolated deployment with the covering index and one million benchmark
closes, a separate PHP process opened and closed 40 more EURUSD positions
on login 9100001 through the trade processor. Each added 0.01 lots and
USD 0.01 profit in November 2025. The writer held each close transaction
open for 30 ms, plus an extra 300 ms on the first close. A second client
sent 22 authenticated November requests with a 35 ms pause between reads.

The first six responses still showed the original 597 EURUSD trades. Later
responses included up to 21 new closes while the writer was active. Every
response showed exactly the volume and profit implied by its trade count.
The other 19 symbol groups stayed unchanged. After the writer finished, the
report showed 637 EURUSD closes, 274.40000000 lots and USD 2,422.12000000.
All account balances reconciled with the ledger.

The median HTTP time during those writes was 20.4 ms. A second run with
40 further closes in a new rate-limit window took 20.5 ms at the median.
These are local observations with one writer and one reader. The
[automated visibility test](../tests/Feature/TradeConcurrencyTest.php)
checks the uncommitted and committed states without a timing threshold.
Use a disposable database for this experiment. Applying bridge events to
benchmark accounts deliberately prevents further use of the historical loader
on that dataset.

## Response size by symbol count

The summary returns one row per distinct symbol in the requested period.
With 10,000 symbols the uncompressed JSON body was **980,010 bytes** (about
957 KiB). A narrow date range can still produce a large response if the
account traded many instruments.

| Distinct symbols | JSON body (bytes) |
| ---: | ---: |
| 20 | 1,970 |
| 1,000 | 98,010 |
| 10,000 | 980,010 |

### Reproduce the measurement

With the Compose stack running, execute the [summary feature test](../tests/Feature/AccountSummaryTest.php).
The environment variable enables printing the byte counts. The test runs
in a transaction on `rostro_testing` and rolls back its fixtures.

```sh
docker compose exec -e REPORT_SUMMARY_BYTES=1 app php artisan test --filter test_summary_returns_all_groups_as_the_number_of_symbols_grows
```

The test calls the authenticated November 2026 summary for one account after
each batch of synthetic closes. It verifies every symbol in order and measures
the serialized response body before compression, excluding HTTP headers.
Each eight-character symbol (`SYM00001` through `SYM10000`) has one close,
`0.25000000` lots and `-1.25000000` realised profit.

With these fixed-width values each additional group costs 98 bytes, including
its separator. Longer symbols, larger totals and additional digits in the
trade count change the result. More trades in an existing group can increase
database work without adding a response row.

The endpoint currently returns all groups. If large reports become common,
measure production response sizes and consider a paginated or downloadable
report with a consistent snapshot so late closes cannot shift totals between
pages. This experiment measures payload size only. The [query plans](#summary-query-plans)
measure the database work on a million closed positions.
