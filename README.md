# TradeLedger

TradeLedger exposes account balances and open positions through a Laravel 13
API and a live positions portal. The local stack runs PHP 8.5, PostgreSQL 16,
Redis 7, Laravel Reverb and a single Apache Kafka 4.2 KRaft broker.

## Start locally

From the repository root with Docker and a recent Compose plugin installed, run

```sh
docker compose up
```

The first run needs internet access to build the images and install the locked
Composer and npm dependencies. The app creates `.env` from `.env.example` if
missing, generates the local app key and Reverb signing secret if needed,
and builds the portal with Vite. After the other services are healthy, it runs
pending migrations and seeds demo accounts before serving requests. Both
the configured and runtime environments must be `local` or `testing` for
demo seeding. Repeat starts preserve existing balances, positions and tokens.
No host PHP, Composer or Node installation is needed.

Fresh accounts use ticket `99887765` for the EURUSD fixtures, leaving
`99887766` available for the Appendix A1 example. Older volumes keep their
original ticket numbers. If that ticket is already in use for the same
login, use an unused ticket and a fresh event UUID for a new trade.

Open [the client portal](http://localhost:8000/) or
[the health endpoint](http://127.0.0.1:8000/up). For background startup with a
readiness check, use `docker compose up -d --wait`. Run `docker compose ps -a`
to check the app, PostgreSQL, Redis, Kafka, Reverb and two trade consumers. The
one-time `kafka-init` container creates both topics and exits with status 0.
Use `docker compose logs app consumer` to inspect startup and processing.

## Watch a trade

On the [sign-in page](http://localhost:8000/), choose Alice and sign in
with the prefilled local demo credentials. Select MT5 account `5012345`.
When **Live updates** appears, run this once in another terminal.

```sh
docker compose exec app php artisan trades:simulate --count=1
```

This leaves one more open position on Alice's first account. To try the
fallback, run `docker compose stop reverb`, wait for **Polling every 5s**,
and repeat the command. Run `docker compose start reverb` to restore live
updates. The client resubscribes and rereads the account. Each run changes
the local demo data.

Reverb checks Redis for restart signals. During a Redis outage it can exit
with status zero. Docker restarts it automatically unless you stopped it
manually. The widget polls while the socket is unavailable.

Enter an exact symbol such as `EURUSD` and press Enter. Clear the field to
show all symbols. The count is for the current page, with `+` if another
page exists. Automatic updates keep the selected page. Refresh returns to
page one and keeps the applied symbol filter. Realised profit is zero while
a position is open. The bridge reports it at close. Unrealised profit and
loss are unavailable. Bid and ask have their own source timestamp and use
the sample SOAP feed by default.

The [Web Component](resources/js/positions.js) uses the same REST endpoints
as the examples below. It accepts a session property with `accountId`, `token`
and an optional [subscription function](resources/js/reverb.js). Only a
successful private subscription enables live mode. Events trigger a fresh
read, with a 1.5-second minimum between refreshes and a 30-second recheck
for missed events. The balance and positions are separate reads and can
briefly straddle a trade. A failed refresh marks the view as stale.

The browser keeps its token in memory. **Sign out** calls `POST /api/logout`
to revoke it. The server then asks Reverb to disconnect sockets for that
token only. This disconnect is best effort. If it fails, or a previously
signed subscription joins late, a socket may still observe update timing.
Account reads and new authorisations always require a valid token.
Closing the tab alone does not revoke a token. The portal
loads scripts and fonts locally. After editing frontend sources, run
`docker compose exec app npm run build` and reload the page. During development
use `docker compose exec app npm run dev` to rebuild on save. Reload the page
after a rebuild. Both modes use same-origin assets and ignore `public/hot`.
See the [incremental jQuery migration plan](docs/frontend-migration.md).

## Try the account API

Both demo users have the local password `password`. Alice owns MT5 logins
`5012345` (USD) and `5012346` (EUR). Bob owns `5012347` (USD). Sign in as
`alice@example.test` or `bob@example.test` to get a Sanctum token and the
list of accounts that user can access.

Send `email` and `password` in the POST body as JSON or form data. The login
endpoint returns 422 if either field appears in the query string, even when
the body also contains valid credentials.

The following Bash example uses curl and Python 3 to select Alice's first
account. The URLs take the **account ID** from the login response. The MT5
login identifies the account in trade events.

```bash
api=http://localhost:8000/api
login=$(curl -fsS "$api/login" -H 'Content-Type: application/json' \
  -d '{"email":"alice@example.test","password":"password"}')
token=$(python3 -c 'import json,sys; print(json.load(sys.stdin)["data"]["token"])' <<< "$login")
id=$(python3 -c 'import json,sys; print(json.load(sys.stdin)["data"]["accounts"][0]["id"])' <<< "$login")

curl -fsS -H "Authorization: Bearer $token" "$api/accounts/$id"
curl -fsS -H "Authorization: Bearer $token" "$api/accounts/$id/positions"
curl -fsS -H "Authorization: Bearer $token" "$api/accounts/$id/positions?symbol=EURUSD"
```

Successful responses wrap the result in `data`. Account and position amounts,
prices and volumes are decimal strings with eight fractional digits. The
positions endpoint returns up to 100 open positions in ascending ticket order
with an optional exact symbol match. If a response includes a top-level `next_after` string,
pass it unchanged as `after` on the next request, keeping the same symbol
filter. For example, a page ending at ticket 123 can be continued with
`?symbol=EURUSD&after=123`. Stop when `next_after` is absent. Each page
reads the current open positions. Start from the first page on refresh.

Comments are untrusted plain text. A stored comment larger than 4,096 UTF-8
bytes stays in PostgreSQL. The API returns `comment: null` and
`comment_omitted: true` for that position.

Errors contain `message`. Invalid credentials or tokens return 401. Missing
accounts and accounts owned by another user both return 404. Validation
failures return 422 with field-specific messages in `errors`.

### API limits and response headers

| Route | Requests per minute | Shared by |
| --- | ---: | --- |
| `POST /api/login` | 12 | Source IP, including invalid attempts |
| `GET /api/accounts/{account}/summary` | 30 | Authenticated user across tokens and accounts |
| Account details, open positions and private channel authorisation | 120 combined | Authenticated user across tokens and accounts |

Each budget resets on the minute. A rejected request returns HTTP 429 with
`{"message":"Too Many Requests"}`. Wait at least `Retry-After` seconds before
retrying. The `X-RateLimit-Limit`, `X-RateLimit-Remaining` and `X-RateLimit-Reset`
headers show the budget, remaining slots and Unix reset time. The widget
shares the longest read deadline with channel authorisation and carries it
across account switches within the current sign-in.

The [limiter](app/Http/Middleware/LimitApiRequests.php) reserves a slot in
one PostgreSQL statement. Concurrent callers share the counter even when
Redis is offline. The table stores a keyed hash for each scope and identity.
New windows occasionally prune inactive rows in bounded batches. Account
routes authenticate first, then count requests before looking up the account.
Failed bearer authentication never reaches the user quota. For a public
deployment, rate-limit unauthenticated traffic at the edge, configure trusted
proxies explicitly and allow for bursts across minute boundaries.

`POST /api/broadcasting/auth` accepts a socket ID and a channel named
`private-accounts.{id}` with a Sanctum bearer token. It applies the account
view policy before signing. Pass both `auth` and `channel_data` to Reverb.
The signed metadata contains an opaque per-token identifier for disconnects.
Each socket supports one channel at a time. The portal disconnects before
switching accounts. Use separate sockets for simultaneous subscriptions.
Missing and foreign accounts both return 403 for
subscriptions. Sign-out remains available even after the read limit is hit.

API responses include a server-generated `X-Request-ID`,
`Cache-Control: private, no-store`, `nosniff`, a no-referrer policy and a policy blocking
framing and resource loading. These apply to errors too. To trace a completed
summary, match the response ID to `request_id` in the `api.summary` JSON log.
It records the UTC day count, group count and aggregate query duration in
milliseconds. See the [concurrent read test](docs/performance.md#reports-during-trade-closes).

```sh
docker compose logs --no-log-prefix app | grep '"message":"api.summary"'
```

### Include quotes on a positions page

Use the token and account ID from the example above to request display prices.

```bash
curl -fsS -H "Authorization: Bearer $token" "$api/accounts/$id/positions?include_quotes=1"
```

Omit `include_quotes` or set it to `0` to skip pricing. Only the query string
can enable quotes. Laravel trims surrounding whitespace before validation.
If the trimmed value is anything other than `0` or `1`, the API returns 422.
Keep `include_quotes=1` on each page, alongside any `symbol` and `after` filters.

The response keeps `data` and any `next_after` cursor and adds a top-level
`quotes` object. Each distinct symbol on the authorised page appears once.
An empty page returns `"quotes": {}`. For example, a page with one priced
symbol and one missing from the feed might include this object.

```json
{
  "EURUSD": {
    "status": "available",
    "bid": "1.08430",
    "ask": "1.08434",
    "timestamp": "2026-11-30T09:15:02.000000Z"
  },
  "GBPUSD": { "status": "unavailable" }
}
```

Bid and ask preserve the source's decimal precision. A missing price, SOAP
failure or Redis outage leaves positions readable with HTTP 200. Valid quotes
remain visible and affected symbols have only `status: unavailable`. Quotes
never change stored profit, balances or ledger entries.

### Summarise closed positions

Use the account ID and token from the login example. Both `from` and `to`
are required query parameters in `YYYY-MM-DD` format.

```bash
curl -fsS -H "Authorization: Bearer $token" \
  "$api/accounts/$id/summary?from=2026-11-01&to=2026-11-30"
```

Both dates include the entire UTC day. Use the same date for a single day.
Invalid dates and reversed ranges return 422. A trade counts on its original
close date once the close has committed, even if it opened before the range
or the bridge delivered its events out of order.

The API returns one row per symbol, sorted by symbol. Volume is in lots and
realised profit is the sum of signed close profits in the account currency.
Both totals are exact decimal strings. Open positions, cash adjustments and
display quotes have no effect on the summary. An example result follows.

```json
{
  "data": [
    {
      "symbol": "EURUSD",
      "trade_count": 2,
      "total_volume": "3.50000001",
      "realised_profit": "1.00000000"
    }
  ]
}
```

A fresh demo starts with no closed trades and returns `{"data":[]}`. To see
activity, [simulate trades](#simulate-trades), wait for the consumers to catch
up and choose dates covering the simulation's last two hours in UTC.

See [response size by symbol count](docs/performance.md#response-size-by-symbol-count)
for measurements and a repeatable test with up to 10,000 symbols.

### Load a million closed positions

This optional command creates **1,000 additional demo users and USD accounts**
with synthetic 2025 trading history and matching ledger entries. It runs only
in local and testing environments. Normal startup leaves these accounts out.
Use a local database with space for the data, indexes and PostgreSQL logs.

```sh
docker compose exec app php artisan performance:seed --count=1000000
```

The count is the desired total. To resume an interrupted run, repeat the same
command. A completed rerun verifies the data without posting trades again.
You can start with `--count=10000` and later increase the target. All runs
reserve the same 1,000 accounts. Decreasing the total is refused.

The command prints the first busy account's API ID. To try it, use the
[login example](#try-the-account-api) with `benchmark-9100001@example.test`
and the local password `password`. Use the new token and ID from that login.

```bash
curl -fsS -H "Authorization: Bearer $token" \
  "$api/accounts/$id/summary?from=2025-11-01&to=2025-11-30"
```

For a less active account, sign in as `benchmark-9100500@example.test`.
See [summary query plans](docs/performance.md#summary-query-plans) for the
before and after timings, index costs and reproduction steps. The
[benchmark data](docs/performance.md#benchmark-data) section covers the
distribution and verification checks.

## Simulate trades

After startup, run this in a second terminal. **Each run changes the demo
balances and positions** as the workers consume the messages.

```sh
docker compose exec app php artisan trades:simulate --count=500
```

`--count` is the total number of Kafka records and defaults to 500. Both
the configured application environment and the Artisan runtime must be
`local` or `testing`. The command checks all three seeded logins, their
owners' email addresses and their currencies before connecting to Kafka.

The 500-record run sends 235 opens, 225 closes, 10 balance adjustments,
25 exact replays of closes and 5 malformed JSON messages. Of the 225 closes,
25 arrive before their opens. Their timestamps still reflect the real trade
order. Smaller runs stop at the requested count and leave an open position
if there is only room for one half of a pair.

On delivery failure the command stops and reports how many records Kafka
acknowledged. If a run stops after sending an early close and its matching
open never arrives, the close stays pending without changing the balance.
**Rerunning starts a new simulation** with fresh event UUIDs and position
IDs. It cannot complete the interrupted pair. Once the workers catch up,
check for unresolved closes with

```sh
docker compose exec postgres psql -U rostro -d rostro -c 'SELECT event_id, account_id, position_id FROM pending_events WHERE rejection_reason IS NULL'
```

The simulator varies entry prices, price moves, sides and lot sizes. It
assumes 100,000 units per EURUSD lot and 100 ounces per XAUUSD lot. For
the EUR account it trades EURUSD and converts the USD result at the exit
price, rounding half up to cents. The consumer always receives realised
profit in the account currency.

Publication finishes before processing is guaranteed to complete. Follow
`docker compose logs -f consumer` and check group lag below. Once caught up,
a successful 500-record run adds 470 applied events, 235 ledger entries
and 10 open positions. All early closes should be settled and the five
malformed records should be on the dead-letter topic. Compare each balance
with its ledger using

```sh
docker compose exec postgres psql -U rostro -d rostro -c 'SELECT a.login, a.balance, SUM(l.amount) AS ledger_total FROM trading_accounts a JOIN ledger_entries l ON l.account_id = a.id GROUP BY a.id ORDER BY a.login'
```

### Ingestion checks on a disposable stack

I ran the simulator with both consumers and a single local broker. Counts
below are changes from each run. I timed the larger runs from starting the
command until a PostgreSQL poll first saw all expected events applied.

| Published | Applied once | New ledger entries | Early closes settled | Dead letters | Time |
| ---: | ---: | ---: | ---: | ---: | ---: |
| 500 | 470 | 235 | 25 | 5 | ~3 s |
| 5,000 | 4,700 | 2,350 | 250 | 50 | 23.54 s |
| 5,000 with a consumer restart | 4,700 | 2,350 | 250 | 50 | 29.72 s |

During the restart one worker held all four partitions. Two offsets were
delivered again and both returned `Duplicate`. Once lag reached zero, I
recalculated profit from the Kafka records with decimal arithmetic and
matched the results against positions, ledger entries, balances and the
authenticated summaries. Replaying ten settled records left those tables
and the event receipts unchanged. These timings depend on the machine,
the distribution of logins across partitions and the polling interval.

## Kafka consumers

Compose starts two `php artisan trades:consume` processes in the
`trade-ledger` group after the topics, schema and demo accounts are ready.
The source topic `mt5.trade-events` and the dead-letter topic
`mt5.trade-events.dlq` each start with four partitions on the local broker.
On reused volumes, `kafka-init` verifies at least two source partitions and
an effective dead-letter `max.message.bytes` of at least 2097152. If either
check fails, inspect `docker compose logs kafka-init`, correct the existing
topic configuration and run `docker compose up` again. Initialization
leaves existing settings intact because repartitioning can change key order.
Publish Appendix A1 JSON with the account login as the string key.
Each worker polls sequentially. A retry delays the partitions assigned
to that worker while the other worker continues independently.

Check assignments and committed offsets with

```sh
docker compose exec kafka /opt/kafka/bin/kafka-consumer-groups.sh --bootstrap-server kafka:9092 --group trade-ledger --describe --members --verbose
docker compose exec kafka /opt/kafka/bin/kafka-consumer-groups.sh --bootstrap-server kafka:9092 --group trade-ledger --describe
```

The second command reports `LAG` per partition. A partition that has never
received a record can show a dash. Check [`/up`](http://127.0.0.1:8000/up)
for Laravel liveness and `docker compose ps` for service health. A responsive
HTTP server can still have consumers falling behind.

### Trace a trade

Run `docker compose logs --no-log-prefix -f consumer` and search for the
event UUID in `context.correlation_id`. Operational logs go to stderr as
JSON. Records with no usable UUID, including oversized payloads, use
`mt5.trade-events:<partition>:<offset>`. These diagnostics omit the Kafka
key, payload, terminal comment and monetary values.

| Log message | Meaning |
| --- | --- |
| `trade.applied` | The database committed a change. A deferred close gets its own entry when it settles. |
| `trade.retry` | A transient database failure will be retried after `delay_ms`. |
| `trade.committed` | Kafka acknowledged the offset commit. Check `outcome` for Applied, Duplicate, Deferred or DeadLettered. |
| `trade.deferred_delivery_failed` / `trade.deferred_dead_letter` | A late rejection failed delivery or was recorded as sent. Both reference the original close. |
| `trade.recovery_postponed` / `trade.stopped` | Check recovery or worker health. Per-record failures carry the current event context. |

An event can have a committed database change and a failed offset commit.
On replay look for the same UUID with a `Duplicate` outcome. The database
receipts and ledger remain authoritative if a log entry is missing.

### Delivery and recovery

The workers disable automatic offset storage and commits. Each commits the
specific message synchronously after processing or acknowledged dead-letter
delivery. A new group starts at the earliest available record. If publishing,
committing or another unexpected operation fails, the worker exits before
polling again. Compose restarts it. Replaying a committed trade is safe
because PostgreSQL records the event UUID in the same transaction.

Malformed input and invalid transitions go straight to the dead-letter topic.
Database connection failures, contention and timeouts get up to five processing
attempts per delivery. The four delays are 250 ms, 500 ms, 1 s and 2 s.
Database connection and query times are additional. Data and constraint
violations are permanent. Unexpected database errors stop the worker for
investigation.

Ordinary dead letters retain the original key and value, including invalid
bytes. Headers carry `reason`, `attempts`, `source-topic`, `source-partition`
and `source-offset`. The reason excludes SQL, credentials and terminal text.
The worker allows up to 64 KiB for the combined key and value after Kafka
decompression. Decoding an array into PHP can use many times its JSON size,
so this check runs before parsing and is independent of the broker's
message limit. Larger records go directly to the dead-letter topic.
The worker sends a small diagnostic keyed by partition
and offset, with `diagnostic=oversized`, byte counts and SHA-256 digests.
This omits the original bytes. A broker size error also triggers this fallback
once. The diagnostic requires the same broker acknowledgement as any other
dead letter.

An open can reveal a conflict with a deferred close. PostgreSQL retains the
validated close, rejection reason and source coordinates in the same
transaction as the open. The worker commits the open's offset before
handling those rejections. Every five seconds, including idle polls, workers
check their assigned partitions for up to four undelivered rejections.
They rotate through partitions, taking the earliest outstanding offset in
each before returning to a busy partition. Offsets are local to a partition.
A transient recovery query failure postpones delivery until a later sweep.
Each row is marked sent only after Kafka acknowledges it.

Dead-letter delivery is at least once. The publisher requires a successful
delivery report with `acks=all`. A crash between broker acknowledgement
and saving progress can repeat a dead letter. Use the source topic, partition
and offset to identify repeats. The local broker has a single replica.

Inspect dead-letter headers without printing untrusted values with

```sh
docker compose exec kafka /opt/kafka/bin/kafka-console-consumer.sh --bootstrap-server kafka:9092 --topic mt5.trade-events.dlq --from-beginning --formatter-property print.headers=true --formatter-property print.value=false
```

## Processing trade events

`App\Services\Trades\TradeEventProcessor::process($key, $json)` accepts the
MT5 login as a string key and an Appendix A1 JSON message. The Kafka handler
uses the same validation and transaction and records the source coordinates
for deferred closes.

| Result | Meaning |
| --- | --- |
| `Applied` | An open, close or balance adjustment committed. An open may also settle a waiting close. |
| `Duplicate` | The event UUID was already accepted. No financial changes or notifications were repeated. |
| `Deferred` | A close arrived first. Its validated fields are stored until the matching open arrives. |

The validator requires integer identifiers, a matching login key, a timestamp
with a time zone and exact decimal strings with at most eight fractional
digits. It rejects repeated top-level JSON keys, including equivalent
Unicode escapes, before claiming the event. Other unknown fields are ignored.
New terminal comments are limited to
4,096 UTF-8 bytes. Deferred events retain only validated A1 fields, with UTC
timestamps and decimal strings. Previously accepted closes can still settle
with their original comments. The UTC year must be within
0001–9999. Opening profit is zero. A close must match the symbol, side and full
volume and cannot predate the open. Adjustments use signed `profit` and omit
position-specific fields or set them to null. The bridge supplies realised
profit in the account currency. There is no FX conversion or partial closing.

On upgrade, a replay of a previously accepted trade may exceed the new
limits. Validation precedes the UUID lookup, so the replay can go to the
dead-letter topic even if the original already applied or is awaiting an
open. Before reissuing any trade, use the source coordinates to identify
the original record and check its `event_id` in `processed_events`,
`pending_events` and `ledger_entries`. A new UUID could post it twice.

Each transaction locks the account row before claiming the event UUID in
`processed_events`. This serialises writers for the same login even when the
position does not exist yet. Different accounts can progress independently.
The unique UUID also covers opens and deferred closes, which have no ledger
entry at receipt. A rollback releases the claim for replay.

Accounts start at zero. A PostgreSQL trigger posts each immutable ledger
entry to the balance using exact addition in the same transaction. Direct
balance edits and changes to a funded account's currency are rejected.
PostgreSQL owns both the lock and the write, so there is no Redis lease to
renew while a transaction is running.

Distinct early closes for the same account and position wait for the open.
That lets the consumer acknowledge each stored event without stalling the
partition. The open settles the earliest valid close by `occurred_at`,
breaking ties by ascending event UUID. This assumes one full close per
position. Rejected candidates keep their `pending_events.rejection_reason`
for reconciliation. Only the winning close changes the balance.

Under the account lock the processor checks the projected balance with
Brick Math before applying an adjustment or close. A result outside
`NUMERIC(24,8)` is a permanent event error. An overflowing deferred close
cannot roll back the open or prevent another valid candidate from settling.

Invalid messages and conflicting transitions raise `InvalidTradeEvent`.
Database failures propagate to the caller. Each applied event dispatches
`PositionUpdated` after commit to the private `accounts.{id}` channel with
an empty payload. The consumer sends directly to Reverb after commit with a
one-second HTTP timeout. No separate queue worker is required. The notification
is a refresh hint and has no durable delivery guarantee. Laravel reports
broadcast failures separately so they do not interrupt other notifications
or make a committed trade appear to fail.

## SOAP pricing

The brief supplies two SOAP responses and no live service. With
`PRICING_ENDPOINT` blank, local and testing environments read the
[Appendix A2 success fixture](resources/fixtures/pricing/get-quotes-success.xml).
Other environments require an endpoint. To try the client in a shell, run

```sh
docker compose exec app php artisan tinker --execute='echo json_encode(app(App\Services\Pricing\PricingClient::class)->getQuotes(["EURUSD","XAUUSD"]), JSON_PRETTY_PRINT);'
```

`PricingClient::getQuotes()` returns an immutable `QuoteMap`. Look up a quote
with `$quotes->get('EURUSD')`. A missing symbol returns `null`. Iteration
preserves string symbols such as `0` and `000123`. The map always serializes
as a JSON object, including when empty.

Bid and ask remain decimal strings, including trailing zeros. The UTC
timestamp comes from the source. Both sample quotes are dated
`2026-11-30T09:15:02Z`. Only [opt-in positions reads](#include-quotes-on-a-positions-page)
use the client. Trade consumers run independently of pricing.

Each non-empty page requesting quotes logs `pricing.positions` with the
requested, available and unavailable symbol counts, elapsed milliseconds and
a failure category when applicable. Pricing exceptions log at warning level,
ordinary results at debug level. The event omits account identifiers, symbols,
prices and SOAP payloads. A failed log write leaves the response intact.

Set `PRICING_ENDPOINT` to an HTTP(S) stub reachable from the app container to
exercise the network path. The assumed SOAP 1.1 request uses one
`px:GetQuotes` element with a `px:Symbol` for each distinct symbol, the
namespace `urn:legacy-pricing:v1` and `SOAPAction: "urn:legacy-pricing:v1#GetQuotes"`.
Confirm this format against the provider's WSDL before connecting a live service.

The connection and total timeouts default to one and two seconds respectively
(`PRICING_CONNECT_TIMEOUT` and `PRICING_TIMEOUT`). A batch makes at most one
upstream request.
Responses must be UTF-8 XML without a DTD and are limited to 256 KiB.
The parser accepts an empty quote set and rejects unexpected text in place
of quotes. A `PricingException` distinguishes SOAP faults
(including HTTP 500), timeouts, other transport or HTTP errors, malformed or
oversized responses, invalid symbols and configuration errors.

### Redis quote cache

The application resolves `PricingClient` to a cached client. Redis keeps each
quote for **five seconds** from publication. A hit never extends its lifetime.
Keys include the environment, a fingerprint of the feed and the exact symbol.
This assumes every authorised client sees the same prices for that feed.
The source timestamp is preserved independently of the cache lifetime.

A short Redis script atomically reads the batch and reserves missing symbols.
The caller requests only the symbols it reserved. A second script checks the
owner before replacing each reservation, so a delayed response cannot
overwrite a newer quote. A crashed worker's reservation expires after five
seconds by default, or three seconds beyond a longer configured HTTP timeout.
Callers publish their own results before waiting for others. All symbols
share a 2.5-second wait budget.

Missing symbols and upstream failures have a one-second cooldown. Redis also
keeps that outcome under a key unique to the reservation for the lease
duration. A caller that saw the reservation can still learn the result if
the cooldown expires while another symbol loads. New callers can retry after
one second. A newer entry takes precedence and missing symbols stay absent.
A `PricingException` reports the first failure in request order and carries
the other validated quotes in `$exception->available`, even if one cache
entry was malformed. If Redis cannot coordinate requests, the client reports
a cache failure and avoids a surge of direct SOAP calls. It never substitutes
a zero or an expired price.

The pricing connection uses 250 ms Redis connect and read timeouts. DNS
lookups can add time when a service disappears from the Compose network.
The app and consumers allow one attempt with a one-second timeout per DNS
lookup. A single request can require multiple lookups.

The pricing tests use isolated keys in the real Redis cache database. Four
independent PHP processes exercise simultaneous misses, overlapping batches
and a failing upstream. Loopback HTTP tests exercise a successful request,
a timeout and an oversized stream without a declared length.
Run the pricing tests with

```sh
docker compose exec app php artisan test --filter 'Pricing|QuoteResponseParser|PositionQuotes'
```

## Configuration

The app and Reverb bind to loopback. To change their ports, edit `APP_PORT`
and `REVERB_PUBLIC_PORT` in `.env` and run `docker compose up` again. Reverb
allows browser origins on `localhost` and `127.0.0.1`. To set options before first boot,
copy `.env.example` to `.env` first. On Linux, if the checkout owner has a UID
other than 1000, set `APP_UID` to that UID before building.

| Service | Address inside Compose | Laravel configuration |
| --- | --- | --- |
| PostgreSQL | `postgres:5432` | `DB_CONNECTION=pgsql` and `DB_*` in `.env` |
| Redis | `redis:6379` | `REDIS_HOST`, `CACHE_STORE=redis` and `QUEUE_CONNECTION=redis` |
| Kafka | `kafka:9092` | `KAFKA_BROKERS` in `config/kafka.php` |
| Reverb | `reverb:8080` | Browser port `REVERB_PUBLIC_PORT=8080`, signing secret in `.env` |

PostgreSQL takes its initial database, username and password from the three
`DB_*` values in Compose, all defaulting to `rostro` for local use. Changing these
values later does not reconfigure a populated volume. Sessions use cookies.
Laravel resolves a fresh `RdKafka\Conf` with the configured bootstrap servers for
each client. The broker uses plaintext on the Compose network.

The PHP image builds from `docker/`. Compose runs `docker/start.sh` from the
mounted checkout and keeps Composer and npm dependencies in named volumes.
The app image includes Node 24 for the build and widget tests. Use
`docker compose up --build` after changing the Dockerfile. `docker compose down`
stops the stack and retains named volumes.

## Verify

Once the app is healthy, leave Compose running and run the test suite in a
second terminal.

```sh
docker compose exec app php artisan test
```

The [GitHub Actions workflow](.github/workflows/ci.yml) starts a fresh stack
on pushes and pull requests, runs that suite, then checks the application,
bootstrap files, configuration, database code and routes with Larastan at
level 5. Run the same analysis locally with

```sh
docker compose exec app vendor/bin/phpstan analyse --memory-limit=512M
```

The Artisan test command also runs the JavaScript component tests in jsdom, including
hostile comments, account changes, pagination, polling and rate-limit recovery.
Run just those tests with `docker compose exec app npm test`. The real
WebSocket and Kafka walkthrough above is a separate manual check.

The tests cover authentication, account ownership, position filtering,
decimal precision, database constraints and ledger integrity. Infrastructure
checks cover the portal and health routes, Redis and Kafka. PostgreSQL creates
a separate `rostro_testing` database on a fresh volume. PHPUnit connects to
that database. The Redis check removes its temporary key. Kafka tests inspect
real topic metadata and use simulated delivery and offset failures to avoid
writing test events to the demo group. Simulator tests capture the published
records, check the event mix and profit calculations, and run short batches
through the processor in the test database. PostgreSQL tests force transient errors
and verify the retry sequence. The concurrency tests use a temporary schema
and two independent PHP processes. The trade tests force both writers to
wait on the same account before releasing the lock and reconciling the ledger.
The [login race](tests/Feature/ApiConcurrencyTest.php) makes two requests
compete for the last available slot and checks that only one token is issued. The
[reconciliation tests](tests/Feature/TradeReconciliationTest.php) replay a
mixed batch across two owners, check changed inputs under an existing UUID
and retry a deferred close after a posting failure. To run just the trade tests, use
`docker compose exec app php artisan test --filter Trade`.

If reusing a volume created before the test database was added, create the
missing database once with `docker compose exec postgres createdb -U rostro rostro_testing`
using the default local username. Fresh checkouts need no extra setup.

To check the application connections manually, run these commands. With the
defaults, expect `rostro`, `true` for Redis PING and `1` for the broker count.

```sh
docker compose exec app php artisan tinker --execute='dump(DB::scalar("select current_database()"), Illuminate\Support\Facades\Redis::ping());'
docker compose exec app php artisan tinker --execute='$k = new RdKafka\Producer(app(RdKafka\Conf::class)); dump(count($k->getMetadata(true, null, 5000)->getBrokers()));'
```

To inspect the application tables, Redis keyspace and Kafka topic list, run

```sh
docker compose exec postgres psql -U rostro -d rostro -c '\dt'
docker compose exec redis redis-cli info keyspace
docker compose exec kafka /opt/kafka/bin/kafka-topics.sh --bootstrap-server kafka:9092 --list
```
