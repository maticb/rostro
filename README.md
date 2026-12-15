# TradeLedger

This is an empty Laravel 13 application running on PHP 8.5. It starts with
PostgreSQL 16, Redis 7 and one Apache Kafka 4.2 KRaft broker. Startup leaves
the stock migrations unapplied and creates no users, jobs or topics.

## Start locally

From the repository root with Docker and a recent Compose plugin installed, run

```sh
docker compose up
```

The first run needs internet access to build PHP and install the locked Composer
dependencies. The app copies `.env.example` to `.env` if missing and generates
a key if `APP_KEY` is blank. It waits for the three services to be healthy
before starting Laravel. No host PHP, Composer or Node installation is needed.

Open [the Laravel welcome page](http://127.0.0.1:8000/) or
[the health endpoint](http://127.0.0.1:8000/up). For background startup with a
readiness check, use `docker compose up -d --wait`. Run `docker compose ps` to
see all four services and `docker compose logs app` to inspect startup.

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

The PHP image builds from `docker/`. The checkout is mounted at runtime and
Composer dependencies live in a named volume. Use `docker compose up --build`
after changing the Dockerfile or startup script. `docker compose down` stops the
stack and retains named volumes.

## Verify

Once the app is healthy, leave Compose running and run the test suite in a
second terminal.

```sh
docker compose exec app php artisan test
```

The tests check the welcome and health routes, exact decimal arithmetic in
PostgreSQL, a Redis cache round trip and Kafka broker discovery. PostgreSQL
creates a separate `rostro_testing` database when it initialises a fresh
volume. PHPUnit connects to that database. The Redis check removes its
temporary key and the Kafka check creates no topics.

If reusing a volume created before the test database was added, create the
missing database once with `docker compose exec postgres createdb -U rostro rostro_testing`
using the default local username. Fresh checkouts need no extra setup.

To check the application connections manually, run these commands. With the
defaults, expect `rostro`, `true` for Redis PING and `1` for the broker count.

```sh
docker compose exec app php artisan tinker --execute='dump(DB::scalar("select current_database()"), Illuminate\Support\Facades\Redis::ping());'
docker compose exec app php artisan tinker --execute='$k = new RdKafka\Producer(app(RdKafka\Conf::class)); dump(count($k->getMetadata(true, null, 5000)->getBrokers()));'
```

Check for an empty database, Redis keyspace and Kafka topic list with

```sh
docker compose exec postgres psql -U rostro -d rostro -c '\dt'
docker compose exec redis redis-cli info keyspace
docker compose exec kafka /opt/kafka/bin/kafka-topics.sh --bootstrap-server kafka:9092 --list
```
