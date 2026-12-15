<?php

namespace App\Console\Commands;

use App\Services\Kafka\TradeMessageHandler;
use Illuminate\Console\Command;
use RdKafka\KafkaConsumer;
use RdKafka\TopicPartition;
use RuntimeException;
use Throwable;

class ConsumeTrades extends Command
{
    protected $signature = 'trades:consume';

    protected $description = 'Consume the MT5 trade topic as a member of the trade ledger group';

    private const string READY = '/tmp/trade-consumer-ready';

    public function handle(KafkaConsumer $consumer, TradeMessageHandler $handler): int
    {
        $stopping = false;
        $this->trap([SIGINT, SIGTERM], function () use (&$stopping) {
            $stopping = true;
        });

        $lastHeartbeat = 0;
        $location = 'during subscription';
        try {
            if (is_file(self::READY)) {
                unlink(self::READY);
            }
            $consumer->subscribe([config('kafka.trades')]);
            while (! $stopping) {
                $location = 'during poll';
                $message = $consumer->consume(1000);
                if ($message->err === RD_KAFKA_RESP_ERR_NO_ERROR) {
                    $location = "partition={$message->partition} offset={$message->offset}";
                    $outcome = $handler->handle($message);
                    $consumer->commit($message);
                    $this->line("$location outcome=$outcome");
                } elseif (! in_array($message->err, [RD_KAFKA_RESP_ERR__TIMED_OUT, RD_KAFKA_RESP_ERR__PARTITION_EOF], true)) {
                    throw new RuntimeException('Kafka consumption failed', $message->err);
                }

                if (! $stopping && time() - $lastHeartbeat >= 5 && ($assignment = $consumer->getAssignment())) {
                    touch(self::READY);
                    $lastHeartbeat = time();
                    $location = 'during deferred rejection recovery';
                    $handler->recoverRejectedCloses(array_map(fn (TopicPartition $p) => $p->getPartition(), $assignment));
                }
            }
        } catch (Throwable $error) {
            // Stop before polling another message. Raw SQL exceptions can contain terminal comments.
            $this->error(sprintf('Trade worker stopped %s (%s, code %s).', $location, $error::class, $error->getCode()));

            return self::FAILURE;
        } finally {
            if (is_file(self::READY)) {
                unlink(self::READY);
            }
            $consumer->close();
        }

        return self::SUCCESS;
    }
}
