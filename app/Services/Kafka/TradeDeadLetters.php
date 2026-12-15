<?php

namespace App\Services\Kafka;

use App\Services\Trades\TradeEvent;
use Illuminate\Support\Facades\DB;
use RdKafka\Exception as KafkaException;
use RdKafka\Message;
use RuntimeException;

final readonly class TradeDeadLetters
{
    // Reserve room for record framing and the generated headers.
    private const int MAX_CONTENT_BYTES = KafkaPublisher::MAX_BYTES - 4096;

    public function __construct(private KafkaPublisher $publisher) {}

    public function oversized(?string $key, ?string $value): bool
    {
        return strlen($key ?? '') + strlen($value ?? '') > self::MAX_CONTENT_BYTES;
    }

    public function reject(Message $message, string $reason, int $attempts): string
    {
        $this->publish($message->key, $message->payload, $message->partition, $message->offset, $reason, $attempts);

        return 'DeadLettered';
    }

    /** @param  list<int>  $partitions */
    public function drain(array $partitions, ?TradeEvent $open = null): void
    {
        // The group assigns each source partition to one worker. Limit delivery time between polls.
        $pending = DB::table('pending_events')
            ->whereIn('source_partition', $partitions)
            ->whereNotNull('source_offset')
            ->whereNotNull('rejection_reason')
            ->whereNull('dead_lettered_at')
            ->selectRaw("event_id, payload, payload->>'login' AS login, source_partition, source_offset, rejection_reason")
            ->orderBy('source_offset')
            ->limit(4);
        if ($open !== null) {
            $pending->where('position_id', $open->positionId)
                ->whereRaw("payload->>'login' = ?", [(string) $open->login]);
        }

        foreach ($pending->get() as $close) {
            $this->publish($close->login, $close->payload, $close->source_partition, $close->source_offset, $close->rejection_reason, 1);
            DB::table('pending_events')->where('event_id', $close->event_id)->update(['dead_lettered_at' => now()]);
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

        if (! $this->oversized($key, $value)) {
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
