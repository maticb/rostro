# Account summary performance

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
