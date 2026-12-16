<?php

namespace App\Console\Commands;

use App\Services\Kafka\TradeMessageHandler;
use App\Services\Trades\TradeEventValidator;
use App\Support\Operations;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use RdKafka\KafkaConsumer;
use RdKafka\Message;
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
        $stage = 'subscribe';
        $context = [];
        try {
            if (is_file(self::READY)) {
                unlink(self::READY);
            }
            $consumer->subscribe([config('kafka.trades')]);
            while (! $stopping) {
                $stage = 'poll';
                $context = [];
                $message = $consumer->consume(1000);
                if ($message->err === RD_KAFKA_RESP_ERR_NO_ERROR) {
                    $stage = 'process';
                    $context = [
                        'correlation_id' => $this->correlationId($message),
                        'partition' => $message->partition,
                        'offset' => $message->offset,
                    ];
                    $outcome = $handler->handle($message);
                    $stage = 'commit';
                    $consumer->commit($message);
                    Operations::log('trade.committed', $context + ['outcome' => $outcome]);
                    $context = [];
                    $stage = 'poll';
                } elseif (! in_array($message->err, [RD_KAFKA_RESP_ERR__TIMED_OUT, RD_KAFKA_RESP_ERR__PARTITION_EOF], true)) {
                    throw new RuntimeException('Kafka consumption failed', $message->err);
                }

                /** @var bool $stopping The signal handler can run during a poll. */
                if (! $stopping && time() - $lastHeartbeat >= 5 && ($assignment = $consumer->getAssignment())) {
                    touch(self::READY);
                    $lastHeartbeat = time();
                    $stage = 'recovery';
                    $handler->recoverRejectedCloses(array_map(fn (TopicPartition $p) => $p->getPartition(), $assignment));
                }
            }
        } catch (Throwable $error) {
            // Stop before polling another message. Raw SQL exceptions can contain terminal comments.
            Operations::log('trade.stopped', $context + ['stage' => $stage, 'error' => $error::class], 'error');

            return self::FAILURE;
        } finally {
            if (is_file(self::READY)) {
                unlink(self::READY);
            }
            $consumer->close();
        }

        return self::SUCCESS;
    }

    private function correlationId(Message $message): string
    {
        // The record may fail validation. Never decode an oversized payload just for logging.
        if (! TradeEventValidator::oversized($message->key, $message->payload)) {
            $id = json_decode($message->payload ?? '', true, 32)['event_id'] ?? null;
            if (Str::isUuid($id)) {
                return strtolower($id);
            }
        }

        return config('kafka.trades').":{$message->partition}:{$message->offset}";
    }
}
