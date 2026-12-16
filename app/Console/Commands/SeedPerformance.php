<?php

namespace App\Console\Commands;

use App\Support\DemoEnvironment;
use Database\Seeders\PerformanceDataset;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;

class SeedPerformance extends Command
{
    protected $signature = 'performance:seed {--count=1000000 : Target number of benchmark closes}';

    protected $description = 'Load or resume the local account summary benchmark';

    public function handle(PerformanceDataset $dataset): int
    {
        if (! DemoEnvironment::enabled()) {
            $this->error('Performance data is only available in local and testing environments.');

            return self::FAILURE;
        }

        $value = $this->option('count');
        $count = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
        if ($count === false || (string) $count !== (string) $value) {
            $this->error('--count must be a positive 32-bit integer.');

            return self::INVALID;
        }

        $start = hrtime(true);
        try {
            $account = $dataset->load($count, function (int $completed) use ($count) {
                $this->line("Committed $completed of $count closed positions.");
            });
        } catch (DomainException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        } catch (QueryException $error) {
            $this->error("Database error ({$error->getCode()}). Check for conflicting benchmark identities or retry after recovery.");

            return self::FAILURE;
        }

        $elapsed = intdiv(hrtime(true) - $start, 1_000_000);
        $this->info("Verified $count closed positions and matching ledger entries across 1000 benchmark accounts in {$elapsed} ms.");
        $this->line("Sample account ID $account (benchmark-9100001@example.test), 2025-01-01 through 2025-12-31 UTC.");

        return self::SUCCESS;
    }
}
