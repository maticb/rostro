# TradeLedger

TradeLedger exposes account balances and open positions through a Laravel 13
API. The local stack runs PHP 8.5, PostgreSQL 16, Redis 7 and a single Apache
Kafka 4.2 KRaft broker.

## Start locally

From the repository root with Docker and a recent Compose plugin installed, run

```sh
docker compose up
```

The first run needs internet access to build PHP and install the locked Composer
dependencies. The app copies `.env.example` to `.env` if missing and generates
a key if `APP_KEY` is blank. After the other services are healthy, it runs
pending migrations and seeds demo accounts before serving requests. Demo data
is limited to the local and testing environments. Repeat starts preserve
existing balances, positions and tokens. No host PHP, Composer or Node
installation is needed.

Open [the Laravel welcome page](http://127.0.0.1:8000/) or
[the health endpoint](http://127.0.0.1:8000/up). For background startup with a
readiness check, use `docker compose up -d --wait`. Run `docker compose ps -a`
to check the app, PostgreSQL, Redis, Kafka and two trade consumers. The
one-time `kafka-init` container creates both topics and exits with status 0.
Use `docker compose logs app consumer` to inspect startup and processing.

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

Successful responses wrap the result in `data`. Amounts, prices and volumes
are decimal strings with eight fractional digits. The positions endpoint
returns only open positions and applies an exact symbol match. Comments
are untrusted plain text.

Errors contain `message`. Invalid credentials or tokens return 401. Missing
accounts and accounts owned by another user both return 404. Validation
failures return 422 with field-specific messages in `errors`.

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
The decoded key and value together may use up to 2 MiB minus 4 KiB reserved
for framing and headers. Larger records go directly to the dead-letter topic
before JSON parsing. The worker sends a small diagnostic keyed by partition
and offset, with `diagnostic=oversized`, byte counts and SHA-256 digests.
This omits the original bytes. A broker size error also triggers this fallback
once. The diagnostic requires the same broker acknowledgement as any other
dead letter.

An open can reveal a conflict with a deferred close. PostgreSQL retains the
validated close, rejection reason and source coordinates. The worker tries
up to four matching rejections immediately after processing the open.
Every five seconds, including idle polls, workers also check their assigned
partitions for undelivered rejections in batches of four. This recovers
rejections even if replaying the open exhausts its retries. Each row is
marked sent only after Kafka acknowledges it.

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
digits. It ignores unknown fields. Deferred events retain only validated A1
fields, with UTC timestamps and decimal strings. The UTC year must be within
0001–9999. Opening profit is zero. A close must match the symbol, side and full
volume and cannot predate the open. Adjustments use signed `profit` and omit
position-specific fields or set them to null. The bridge supplies realised
profit in the account currency. There is no FX conversion or partial closing.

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
identifiers only. Local broadcasting uses the log driver. The notification
is a refresh hint and has no durable delivery guarantee. Laravel reports
broadcast failures separately so they do not interrupt other notifications
or make a committed trade appear to fail.

## Configuration

Only the app publishes a port, bound to loopback. To change it, edit `APP_PORT`
in `.env` and run `docker compose up` again. To set options before first boot,
copy `.env.example` to `.env` first. On Linux, if the checkout owner has a UID
other than 1000, set `APP_UID` to that UID before building.

| Service | Address inside Compose | Laravel configuration |
| --- | --- | --- |
| PostgreSQL | `postgres:5432` | `DB_CONNECTION=pgsql` and `DB_*` in `.env` |
| Redis | `redis:6379` | `REDIS_HOST`, `CACHE_STORE=redis` and `QUEUE_CONNECTION=redis` |
| Kafka | `kafka:9092` | `KAFKA_BROKERS` in `config/kafka.php` |

PostgreSQL takes its initial database, username and password from the three
`DB_*` values in Compose, all defaulting to `rostro` for local use. Changing these
values later does not reconfigure a populated volume. Sessions use cookies.
Laravel resolves a fresh `RdKafka\Conf` with the configured bootstrap servers for
each client. The broker uses plaintext on the Compose network.

The PHP image builds from `docker/`. Compose runs `docker/start.sh` from the
mounted checkout and keeps Composer dependencies in a named volume. Use
`docker compose up --build` after changing the Dockerfile. `docker compose down`
stops the stack and retains named volumes.

## Verify

Once the app is healthy, leave Compose running and run the test suite in a
second terminal.

```sh
docker compose exec app php artisan test
```

The tests cover authentication, account ownership, position filtering,
decimal precision, database constraints and ledger integrity. Infrastructure
checks cover the welcome and health routes, Redis and Kafka. PostgreSQL creates
a separate `rostro_testing` database on a fresh volume. PHPUnit connects to
that database. The Redis check removes its temporary key. Kafka tests inspect
real topic metadata and use simulated delivery and offset failures to avoid
writing test events to the demo group. PostgreSQL tests force transient errors
and verify the retry sequence. The concurrency tests use a temporary schema
and two independent PHP processes. Both writers must wait on the same account
before the test releases the lock and reconciles the ledger. To run just the
trade tests, use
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
