# Account summary performance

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

On a fresh PostgreSQL 16.13 Compose deployment, the first load took 91.8 s
including verification. A second run verified the same target in 4.9 s with
no additional postings. These local loader timings include the ledger triggers.
Summary query timing requires a separate measurement.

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

PostgreSQL reported 405 MiB for the database after loading, including the
original demo data. The positions table used 174 MiB and the ledger 208 MiB
including indexes, measured with `pg_total_relation_size`. Allow additional
space for temporary files and WAL during loading. Timing and storage vary by
machine and database maintenance activity.

For `from=2025-11-01&to=2025-11-30`, login `9100001` returned 3,845 trades
across 20 symbols. Its EURUSD row had 597 closes, 274.00000000 lots and
2,421.72000000 USD realised profit. Login `9100500` returned 63 trades across
18 symbols, including 11 EURUSD closes. The dates and logins are repeatable
inputs for comparing query plans.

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
pages. This experiment measures payload size only. Query plans and timings
on a million closed positions require a separate benchmark.
