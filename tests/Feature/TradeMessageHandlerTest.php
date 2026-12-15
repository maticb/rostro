<?php

namespace Tests\Feature;

use App\Services\Kafka\KafkaPublisher;
use App\Services\Kafka\TradeMessageHandler;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RdKafka\KafkaConsumer;
use RdKafka\Message;
use RdKafka\TopicPartition;
use RuntimeException;
use Tests\Support\TradeEvents;

class TradeMessageHandlerTest extends TradingTestCase
{
    private MockInterface $publisher;

    private TradeMessageHandler $handler;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        $this->publisher = $this->mock(KafkaPublisher::class);
        $this->handler = app(TradeMessageHandler::class);
    }

    private function record(array|string|null $data, int $offset = 0): Message
    {
        $message = new Message;
        $message->err = RD_KAFKA_RESP_ERR_NO_ERROR;
        $message->topic_name = 'mt5.trade-events';
        $message->partition = 3;
        $message->offset = $offset;
        $message->key = '5012345';
        $message->payload = is_array($data) ? json_encode($data, JSON_THROW_ON_ERROR) : $data;

        return $message;
    }

    private function expectRejection(Message $record, string $reason, int $attempts): void
    {
        $this->publisher->shouldReceive('publish')->once()->with(
            'mt5.trade-events.dlq', $record->key, $record->payload, [
                'source-topic' => 'mt5.trade-events',
                'source-partition' => '3',
                'source-offset' => (string) $record->offset,
                'reason' => $reason,
                'attempts' => (string) $attempts,
            ],
        );
    }

    public function test_poison_records_are_rejected_immediately_and_the_next_credit_applies_once(): void
    {
        $bad = $this->record("\xff{");
        $tombstone = $this->record(null, 1);
        $wrongKey = $this->record(TradeEvents::adjustment('20'), 2);
        $wrongKey->key = '5012346';
        $this->expectRejection($bad, 'Invalid JSON', 1);
        $this->expectRejection($tombstone, 'Invalid JSON', 1);
        $this->expectRejection($wrongKey, 'Message key must match a positive integer login', 1);
        foreach ([$bad, $tombstone, $wrongKey] as $message) {
            $this->assertSame('DeadLettered', $this->handler->handle($message));
        }

        $credit = $this->record(TradeEvents::adjustment('0.00000001'), 3);
        $this->assertSame('Applied', $this->handler->handle($credit));
        $this->assertSame('Duplicate', $this->handler->handle($credit));
        $this->assertSame('10000.00000001', $this->primary->refresh()->balance);
        $this->assertDatabaseCount('processed_events', 1);
        Sleep::assertNeverSlept();
    }

    public static function oversizedRecords(): iterable
    {
        yield 'oversized value' => [7, 3 * 1024 * 1024];
        yield 'combined size with large key' => [1024 * 1024, 1024 * 1024];
    }

    #[DataProvider('oversizedRecords')]
    public function test_oversized_input_is_replaced_with_a_bounded_diagnostic_before_the_next_trade(int $keyBytes, int $bytes): void
    {
        $message = $this->record(str_repeat('x', $bytes), 28);
        $message->key = str_repeat('5', $keyBytes);
        $this->publisher->shouldReceive('publish')->once()->withArgs(
            function ($topic, $dlqKey, $value, $headers) use ($message) {
                $this->assertSame('mt5.trade-events.dlq', $topic);
                $this->assertLessThan(1024, strlen($dlqKey ?? '') + strlen($value));
                $this->assertSame('3', $headers['source-partition']);
                $this->assertSame('28', $headers['source-offset']);
                $this->assertSame('1', $headers['attempts']);
                $this->assertSame('oversized', $headers['diagnostic']);
                $this->assertSame('Decoded trade exceeds the size limit', $headers['reason']);
                $detail = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame(strlen($message->key), $detail['key_bytes']);
                $this->assertSame(strlen($message->payload), $detail['value_bytes']);
                $this->assertSame(hash('sha256', $message->key), $detail['key_sha256']);
                $this->assertSame(hash('sha256', $message->payload), $detail['value_sha256']);

                return true;
            },
        );
        $this->assertSame('DeadLettered', $this->handler->handle($message));
        $this->assertSame('Applied', $this->handler->handle($this->record(TradeEvents::adjustment('0.01'), 29)));
        $this->assertSame('10000.01000000', $this->primary->refresh()->balance);
        Sleep::assertNeverSlept();
    }

    public function test_broker_size_error_falls_back_once_and_still_requires_acknowledgement(): void
    {
        $message = $this->record('{');
        $this->publisher->shouldReceive('publish')->once()->ordered()
            ->andThrow(new RuntimeException('Broker refused record size', RD_KAFKA_RESP_ERR_MSG_SIZE_TOO_LARGE));
        $this->publisher->shouldReceive('publish')->once()->ordered()
            ->andThrow(new RuntimeException('Diagnostic delivery failed', RD_KAFKA_RESP_ERR_MSG_SIZE_TOO_LARGE));

        $this->expectExceptionMessage('Diagnostic delivery failed');
        $this->handler->handle($message);
    }

    public function test_transient_failure_retries_the_entire_transaction_and_recovers(): void
    {
        $this->failLedgerAttempts(2);
        $record = $this->record(TradeEvents::adjustment('0.10'));
        $this->assertSame('Applied', $this->handler->handle($record));
        Sleep::assertSequence([Sleep::for(250)->milliseconds(), Sleep::for(500)->milliseconds()]);
        $this->assertSame(3, DB::scalar('SELECT last_value FROM trade_attempts'));
        $this->assertSame('10000.10000000', $this->primary->refresh()->balance);
        $this->assertSame(2, $this->primary->ledgerEntries()->count());
        $this->assertDatabaseCount('processed_events', 1);
    }

    public function test_fifth_transient_failure_goes_to_dlq_without_exposing_database_details(): void
    {
        $this->failLedgerAttempts(5);
        $record = $this->record(TradeEvents::adjustment('-1.00'));
        $this->expectRejection($record, 'Database contention or timeout (55P03)', 5);
        $this->assertSame('DeadLettered', $this->handler->handle($record));
        Sleep::assertSequence([
            Sleep::for(250)->milliseconds(), Sleep::for(500)->milliseconds(),
            Sleep::for(1000)->milliseconds(), Sleep::for(2000)->milliseconds(),
        ]);
        $this->assertSame(5, DB::scalar('SELECT last_value FROM trade_attempts'));
        $this->assertDatabaseCount('processed_events', 0);
        $this->assertSame('10000.00000000', $this->primary->refresh()->balance);
        $this->assertSame('Applied', $this->handler->handle($this->record(TradeEvents::adjustment('1'), 1)));
        $this->assertSame('10001.00000000', $this->primary->refresh()->balance);
    }

    public function test_constraint_violation_is_permanent_but_a_broken_schema_stops_consumption(): void
    {
        $record = $this->record(TradeEvents::adjustment('-1'));
        DB::statement('ALTER TABLE ledger_entries ADD CONSTRAINT positive_test CHECK (amount > 0)');
        $this->expectRejection($record, 'Database rejected trade (23514)', 1);
        $this->assertSame('DeadLettered', $this->handler->handle($record));
        Sleep::assertNeverSlept();

        DB::statement('ALTER TABLE processed_events RENAME TO missing_receipts');
        $this->expectException(QueryException::class);
        $this->handler->handle($record);
    }

    public function test_replay_of_open_retries_unsent_late_rejection_with_original_coordinates(): void
    {
        $close = array_replace(TradeEvents::close(), ['side' => 'sell']);
        $early = $this->record($close, 17);
        $open = $this->record(TradeEvents::open(), 21);
        $this->assertSame('Deferred', $this->handler->handle($early));
        $this->publisher->shouldReceive('publish')->once()->ordered()->andThrow(new RuntimeException('DLQ unavailable'));
        try {
            $this->handler->handle($open);
            $this->fail('A failed delivery must stop the worker');
        } catch (RuntimeException $error) {
            $this->assertSame('DLQ unavailable', $error->getMessage());
        }
        $this->assertDatabaseHas('positions', ['position_id' => 456, 'closed_at' => null]);
        $this->assertDatabaseHas('pending_events', ['event_id' => $close['event_id'], 'dead_lettered_at' => null]);

        $this->publisher->shouldReceive('publish')->once()->ordered()->withArgs(
            function ($topic, $key, $json, $headers) use ($close) {
                $this->assertSame('mt5.trade-events.dlq', $topic);
                $this->assertSame('5012345', $key);
                $this->assertSame($close['event_id'], json_decode($json, true)['event_id']);
                $this->assertSame('17', $headers['source-offset']);
                $this->assertSame('3', $headers['source-partition']);
                $this->assertSame('Close does not match the open position', $headers['reason']);

                return true;
            },
        );
        $this->assertSame('Duplicate', $this->handler->handle($open));
        $this->assertNotNull(DB::table('pending_events')->sole()->dead_lettered_at);
        $this->assertSame('Duplicate', $this->handler->handle($open));
        $this->assertSame('10000.00000000', $this->primary->refresh()->balance);
        Sleep::assertNeverSlept();
    }

    public function test_failed_dlq_delivery_prevents_commit_and_further_polling(): void
    {
        $consumer = $this->mock(KafkaConsumer::class);
        $consumer->shouldReceive('subscribe')->once()->with(['mt5.trade-events']);
        $consumer->shouldReceive('consume')->once()->andReturn($this->record('{'));
        $consumer->shouldReceive('getAssignment')->andReturn([]);
        $consumer->shouldNotReceive('commit');
        $consumer->shouldReceive('close')->once();
        $this->publisher->shouldReceive('publish')->once()->andThrow(new RuntimeException('DLQ unavailable'));

        $this->artisan('trades:consume')->assertFailed();
        Sleep::assertNeverSlept();
    }

    public function test_idle_worker_recovers_a_rejected_close_even_after_open_replay_exhausts_retries(): void
    {
        $close = array_replace(TradeEvents::close(), ['side' => 'sell']);
        $open = $this->record(TradeEvents::open(), 6);
        $this->assertSame('Deferred', $this->handler->handle($this->record($close, 5)));
        $this->publisher->shouldReceive('publish')->once()->ordered()->andThrow(new RuntimeException('DLQ unavailable'));
        try {
            $this->handler->handle($open);
            $this->fail('Expected failure after the open committed');
        } catch (RuntimeException $error) {
            $this->assertSame('DLQ unavailable', $error->getMessage());
        }

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION pg_temp.block_replay() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'transient failure' USING ERRCODE = '55P03';
            END;
            $$;
            CREATE TRIGGER block_replay BEFORE INSERT ON processed_events
                FOR EACH ROW EXECUTE FUNCTION pg_temp.block_replay();
            SQL);
        $this->expectRejection($open, 'Database contention or timeout (55P03)', 5);
        $this->assertSame('DeadLettered', $this->handler->handle($open));
        DB::statement('DROP TRIGGER block_replay ON processed_events');
        $this->assertNull(DB::table('pending_events')->sole()->dead_lettered_at);

        $this->publisher->shouldReceive('publish')->once()->withArgs(
            function ($topic, $key, $json, $headers) use ($close) {
                $this->assertSame('mt5.trade-events.dlq', $topic);
                $this->assertSame('5012345', $key);
                $this->assertSame($close['event_id'], json_decode($json, true)['event_id']);
                $this->assertSame('5', $headers['source-offset']);
                $this->assertSame('3', $headers['source-partition']);
                $this->assertNull(DB::table('pending_events')->sole()->dead_lettered_at);

                return true;
            },
        );
        $this->idlePoll(1);
        $this->assertNull(DB::table('pending_events')->sole()->dead_lettered_at);
        $this->idlePoll(3);
        $this->assertNotNull(DB::table('pending_events')->sole()->dead_lettered_at);
        $this->idlePoll(3);
        $this->assertDatabaseHas('positions', ['position_id' => 456, 'closed_at' => null]);
        $this->assertDatabaseCount('processed_events', 2);
        $this->assertSame('10000.00000000', $this->primary->refresh()->balance);
        $this->assertSame(1, $this->primary->ledgerEntries()->count());
    }

    public function test_rejected_close_backlog_is_drained_in_bounded_batches_without_reposting(): void
    {
        $delivered = [];
        $this->publisher->shouldReceive('publish')->times(5)
            ->andReturnUsing(function ($topic, $key, $value, $headers) use (&$delivered) {
                $delivered[] = $headers['source-offset'];
            });
        foreach (range(0, 4) as $offset) {
            $close = array_replace(TradeEvents::close(), ['side' => 'sell']);
            $this->assertSame('Deferred', $this->handler->handle($this->record($close, $offset)));
        }
        $this->assertSame('Applied', $this->handler->handle($this->record(TradeEvents::open(), 5)));
        $this->assertSame(['0', '1', '2', '3'], $delivered);
        $this->idlePoll(3);
        $this->assertSame(['0', '1', '2', '3', '4'], $delivered);
        $this->assertSame(5, DB::table('pending_events')->whereNotNull('dead_lettered_at')->count());
        $this->assertSame('10000.00000000', $this->primary->refresh()->balance);
        $this->assertSame(1, $this->primary->ledgerEntries()->count());
    }

    private function idlePoll(int $partition): void
    {
        $timeout = new Message;
        $timeout->err = RD_KAFKA_RESP_ERR__TIMED_OUT;
        $stop = new Message;
        $stop->err = RD_KAFKA_RESP_ERR__FAIL;
        $consumer = $this->mock(KafkaConsumer::class);
        $consumer->shouldReceive('subscribe')->once()->with(['mt5.trade-events']);
        $consumer->shouldReceive('consume')->twice()->andReturn($timeout, $stop);
        $consumer->shouldReceive('getAssignment')->andReturn([new TopicPartition('mt5.trade-events', $partition)]);
        $consumer->shouldNotReceive('commit');
        $consumer->shouldReceive('close')->once();
        $this->artisan('trades:consume')->assertFailed();
    }

    public function test_commits_follow_acknowledgement_and_processing_and_stop_on_commit_failure(): void
    {
        $bad = $this->record('{');
        $credit = $this->record(TradeEvents::adjustment('0.01'), 1);
        $balanceAtCommit = null;
        $consumer = $this->mock(KafkaConsumer::class);
        $consumer->shouldReceive('subscribe')->once()->with(['mt5.trade-events']);
        $consumer->shouldReceive('getAssignment')->andReturn([]);
        $consumer->shouldReceive('consume')->twice()->andReturn($bad, $credit);
        $this->publisher->shouldReceive('publish')->once()->globally()->ordered();
        $consumer->shouldReceive('commit')->once()->with($bad)->globally()->ordered();
        $consumer->shouldReceive('commit')->once()->with($credit)->globally()->ordered()
            ->andReturnUsing(function () use (&$balanceAtCommit) {
                $balanceAtCommit = $this->primary->refresh()->balance;
                throw new RuntimeException('Simulated group rebalance');
            });
        $consumer->shouldReceive('close')->once();

        $this->artisan('trades:consume')->assertFailed();
        $this->assertSame('10000.01000000', $balanceAtCommit);
        $this->assertSame('Duplicate', $this->handler->handle($credit));
        $this->assertSame('10000.01000000', $this->primary->refresh()->balance);
        $this->assertSame(2, $this->primary->ledgerEntries()->count());
    }

    private function failLedgerAttempts(int $count): void
    {
        // A PostgreSQL sequence survives savepoint rollback, so the next attempt can succeed.
        DB::unprepared(<<<SQL
            CREATE TEMP SEQUENCE trade_attempts;
            CREATE FUNCTION pg_temp.fail_ledger() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF nextval('trade_attempts') <= {$count} THEN
                    RAISE EXCEPTION 'private database details' USING ERRCODE = '55P03';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER fail_ledger BEFORE INSERT ON ledger_entries
                FOR EACH ROW EXECUTE FUNCTION pg_temp.fail_ledger();
            SQL);
    }
}
