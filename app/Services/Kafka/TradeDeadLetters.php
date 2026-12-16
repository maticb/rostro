<?php

namespace App\Services\Kafka;

use App\Services\Trades\TradeEventValidator;
use App\Support\Operations;
use Illuminate\Support\Facades\DB;
use RdKafka\Exception as KafkaException;
use RdKafka\Message;
use RuntimeException;
use Throwable;

final class TradeDeadLetters
{
    private int $lastPartition = -1;

    public function __construct(private readonly KafkaPublisher $publisher) {}

    public function reject(Message $message, string $reason, int $attempts): string
    {
        $this->publish($message->key, $message->payload, $message->partition, $message->offset, $reason, $attempts);

        return 'DeadLettered';
    }

    /** @param  list<int>  $partitions */
    public function drain(array $partitions): void
    {
        // Offsets are comparable only within one partition. Resume after the last successful send,
        // even when a rebalance changes the order of the assigned partitions.
        sort($partitions);
        $start = array_find_key($partitions, fn (int $id) => $id > $this->lastPartition) ?? 0;
        $queue = array_merge(array_slice($partitions, $start), array_slice($partitions, 0, $start));

        $pending = DB::table('pending_events')
            ->whereNotNull('source_offset')
            ->whereNotNull('rejection_reason')
            ->whereNull('dead_lettered_at')
            ->selectRaw("event_id, payload, payload->>'login' AS login, source_partition, source_offset, rejection_reason")
            ->orderBy('source_offset');

        // One indexed lookup per turn. Skip empty partitions for the rest of the sweep.
        $sent = 0;
        while ($sent < 4 && $queue) {
            $partition = array_shift($queue);
            $close = (clone $pending)->where('source_partition', $partition)->first();
            if (! $close) {
                continue;
            }
            $context = [
                'correlation_id' => $close->event_id,
                'partition' => $close->source_partition,
                'offset' => $close->source_offset,
            ];
            try {
                $this->publish($close->login, $close->payload, $close->source_partition, $close->source_offset, $close->rejection_reason, 1);
                DB::table('pending_events')->where('event_id', $close->event_id)->update(['dead_lettered_at' => now()]);
            } catch (Throwable $error) {
                Operations::log('trade.deferred_delivery_failed', $context, 'warning');

                throw $error;
            }
            Operations::log('trade.deferred_dead_letter', $context);
            $this->lastPartition = $partition;
            $queue[] = $partition;
            $sent++;
        }
    }

    private function publish(?string $key, ?string $value, int $partition, int $offset, string $reason, int $attempts): void
    {
        $topic = config('kafka.dead_letters');
        $headers = [
            'source-topic' => config('kafka.trades'),
            'source-partition' => (string) $partition,
            'source-offset' => (string) $offset,
            'reason' => $reason,
            'attempts' => (string) $attempts,
        ];

        if (! TradeEventValidator::oversized($key, $value)) {
            try {
                $this->publisher->publish($topic, $key, $value, $headers);

                return;
            } catch (KafkaException|RuntimeException $error) {
                if ($error->getCode() !== RD_KAFKA_RESP_ERR_MSG_SIZE_TOO_LARGE) {
                    throw $error;
                }
            }
        }

        // A compressed batch can fit on the source broker and exceed the outgoing limit.
        // Attempt a small diagnostic once. Its delivery must also be acknowledged.
        $headers['diagnostic'] = 'oversized';
        $diagnostic = json_encode([
            'key_bytes' => strlen($key ?? ''),
            'value_bytes' => strlen($value ?? ''),
            'key_sha256' => $key === null ? null : hash('sha256', $key),
            'value_sha256' => $value === null ? null : hash('sha256', $value),
        ], JSON_THROW_ON_ERROR);
        $this->publisher->publish($topic, "$partition:$offset", $diagnostic, $headers);
    }
}
