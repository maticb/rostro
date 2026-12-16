<?php

namespace App\Console\Commands;

use App\Models\TradingAccount;
use App\Services\Kafka\KafkaPublisher;
use App\Services\Trades\TradeEvent;
use App\Services\Trades\TradeSimulator;
use App\Support\DemoEnvironment;
use Illuminate\Console\Command;
use RdKafka\Exception as KafkaException;
use RuntimeException;

class SimulateTrades extends Command
{
    protected $signature = 'trades:simulate {--count=500 : Total Kafka records, including duplicates and malformed messages}';

    protected $description = 'Publish synthetic MT5 events for the local demo accounts';

    public function handle(TradeSimulator $simulator): int
    {
        if (! DemoEnvironment::enabled()) {
            $this->error('Trade simulation is only available in local and testing environments.');

            return self::FAILURE;
        }

        $value = $this->option('count');
        $count = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($count === false || (string) $count !== (string) $value) {
            $this->error('--count must be a positive integer.');

            return self::INVALID;
        }

        /** @var array<int, array{currency: string, email: string}> $accounts */
        $accounts = TradingAccount::join('users', 'users.id', '=', 'trading_accounts.user_id')
            ->whereIn('login', array_keys(TradeSimulator::ACCOUNTS))
            ->orderBy('login')->get(['login', 'currency', 'users.email'])
            ->mapWithKeys(fn (TradingAccount $account) => [$account->login => $account->only('currency', 'email')])
            ->all();
        if ($accounts !== TradeSimulator::ACCOUNTS) {
            $this->error('Expected the three seeded demo accounts with their original owners and currencies.');

            return self::FAILURE;
        }

        try {
            $publisher = app(KafkaPublisher::class);
        } catch (KafkaException|RuntimeException $error) {
            $this->error("Kafka producer setup failed (code {$error->getCode()}). No records were sent.");

            return self::FAILURE;
        }

        $topic = config('kafka.trades');
        $totals = array_fill_keys([TradeEvent::OPENED, TradeEvent::CLOSED, TradeEvent::ADJUSTED, 'early', 'duplicate', 'malformed'], 0);
        $sent = 0;
        foreach ($simulator->messages($count) as [$key, $payload, $scenario]) {
            try {
                $publisher->publish($topic, $key, $payload);
            } catch (KafkaException|RuntimeException $error) {
                $this->error("Kafka acknowledged $sent of $count records. Stopped on delivery error {$error->getCode()}.");
                if ($sent > 0) {
                    $this->warn('Check for pending closes. A new simulation uses fresh IDs and cannot resume this run.');
                }

                return self::FAILURE;
            }
            $totals[$scenario]++;
            $sent++;
        }

        $unit = $sent === 1 ? 'record' : 'records';
        $this->info("Published $sent $unit to $topic.");
        $this->line(sprintf(
            'Opens %d, closes %d (%d sent before open), adjustments %d, duplicates %d, malformed %d.',
            $totals[TradeEvent::OPENED], $totals[TradeEvent::CLOSED] + $totals['early'], $totals['early'],
            $totals[TradeEvent::ADJUSTED], $totals['duplicate'], $totals['malformed'],
        ));

        return self::SUCCESS;
    }
}
