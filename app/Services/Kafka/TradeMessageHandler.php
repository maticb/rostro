<?php

namespace App\Services\Kafka;

use App\Services\Trades\InvalidTradeEvent;
use App\Services\Trades\TradeEvent;
use App\Services\Trades\TradeEventProcessor;
use App\Services\Trades\TradeEventValidator;
use Illuminate\Database\LostConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use PDOException;
use RdKafka\Message;

final readonly class TradeMessageHandler
{
    private const int MAX_ATTEMPTS = 5;

    public function __construct(
        private TradeEventValidator $validator,
        private TradeEventProcessor $processor,
        private TradeDeadLetters $deadLetters,
    ) {}

    public function handle(Message $message): string
    {
        if ($this->deadLetters->oversized($message->key, $message->payload)) {
            return $this->deadLetters->reject($message, 'Decoded trade exceeds the size limit', 1);
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                $event = $this->validator->parse($message->key, $message->payload);
                $result = $this->processor->apply($event, $message->partition, $message->offset);
                break;
            } catch (InvalidTradeEvent $error) {
                return $this->deadLetters->reject($message, $error->getMessage(), $attempt);
            } catch (PDOException|LostConnectionException $error) {
                $state = (string) $error->getCode();
                $class = substr($state, 0, 2);
                if (in_array($class, ['22', '23'], true)) {
                    return $this->deadLetters->reject($message, "Database rejected trade ($state)", $attempt);
                }

                $reason = $this->transientReason($error);
                if ($attempt === self::MAX_ATTEMPTS) {
                    return $this->deadLetters->reject($message, $reason, $attempt);
                }
                Sleep::for(250 * 2 ** ($attempt - 1))->milliseconds();
            }
        }

        // Also run on replay if the open committed but a late rejection was not acknowledged.
        if ($event->type === TradeEvent::OPENED) {
            $this->deadLetters->drain([$message->partition], $event);
        }

        return $result->name;
    }

    /** @param  list<int>  $partitions */
    public function recoverRejectedCloses(array $partitions): void
    {
        try {
            $this->deadLetters->drain($partitions);
        } catch (PDOException|LostConnectionException $error) {
            // The rows are durable. A database outage must not bypass the normal per-record retries.
            logger()->warning('Deferred rejection delivery postponed', ['reason' => $this->transientReason($error)]);
        }
    }

    private function transientReason(PDOException|LostConnectionException $error): string
    {
        $state = (string) $error->getCode();
        $class = substr($state, 0, 2);
        // PDO may return driver code 7 instead of SQLSTATE on connection failure.
        if ($error instanceof LostConnectionException || $class === '08' || in_array($state, ['7', 'HY000', '57P01', '57P02', '57P03'], true)) {
            DB::purge();

            return 'Database connection unavailable';
        }
        if (in_array($class, ['40', '53'], true) || in_array($state, ['55P03', '57014'], true)) {
            return "Database contention or timeout ($state)";
        }

        // A broken deployment must not silently drain the topic into the DLQ.
        throw $error;
    }
}
