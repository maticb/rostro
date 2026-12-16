<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

abstract class DatabaseConcurrencyTestCase extends TestCase
{
    protected string $schema;

    protected function setUp(): void
    {
        parent::setUp();

        // Other connections need committed fixtures. Isolate them from the transactional suite.
        $this->assertSame('rostro_testing', DB::scalar('SELECT current_database()'));
        $this->schema = 'race_test_'.bin2hex(random_bytes(6));
        DB::statement("CREATE SCHEMA {$this->schema}");
        $this->beforeApplicationDestroyed(function () {
            DB::statement('RESET search_path');
            DB::statement("DROP SCHEMA {$this->schema} CASCADE");
        });
        DB::statement("SET search_path TO {$this->schema}");
        $this->artisan('migrate')->assertSuccessful();
        $this->seed();
    }

    protected function runContendingWorkers(string $script, callable $lock, array $first, array $second): array
    {
        $workers = [];
        try {
            foreach ([$first, $second] as $input) {
                $workers[] = new Process(
                    [PHP_BINARY, base_path("tests/Support/$script"), $this->schema],
                    base_path(),
                    ['APP_ENV' => 'testing', 'DB_DATABASE' => 'rostro_testing', 'DB_URL' => '', 'BROADCAST_CONNECTION' => 'null'],
                    json_encode($input, JSON_THROW_ON_ERROR),
                    20,
                );
            }

            DB::transaction(function () use ($workers, $lock) {
                $lock();
                foreach ($workers as $worker) {
                    $worker->start();
                }

                $pids = [];
                foreach ($workers as $worker) {
                    $ready = $worker->waitUntil(fn ($type, $line) => $type === Process::OUT && ctype_digit(trim($line)));
                    $this->assertTrue($ready, $worker->getErrorOutput());
                    $pids[] = (int) $worker->getOutput();
                }

                $deadline = microtime(true) + 5;
                do {
                    $blocked = DB::scalar('SELECT count(DISTINCT pid) FROM pg_locks WHERE NOT granted AND pid IN (?, ?)', $pids);
                    if ($blocked === 2) {
                        break;
                    }
                    usleep(10000);
                } while (microtime(true) < $deadline);
                $this->assertSame(2, $blocked, 'Both workers must be waiting for a lock before release');
            });

            $results = [];
            foreach ($workers as $worker) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
                $lines = explode(PHP_EOL, trim($worker->getOutput()));
                $results[] = array_slice($lines, 1);
            }

            return $results;
        } finally {
            foreach ($workers as $worker) {
                $worker->stop();
            }
        }
    }
}
