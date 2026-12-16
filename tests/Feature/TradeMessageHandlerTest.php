<?php

namespace Tests\Feature;

use App\Services\Kafka\KafkaPublisher;
use App\Services\Kafka\TradeMessageHandler;
use App\Services\Trades\TradeEventProcessor;
use App\Services\Trades\TradeEventResult;
use App\Services\Trades\TradeEventValidator;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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

    public function test_duplicate_fields_go_to_the_dlq_before_claiming_or_posting_the_adjustment(): void
    {
        $valid = TradeEvents::adjustment('-30');
        $prefix = substr(json_encode($valid, JSON_THROW_ON_ERROR), 0, -1);
        foreach (['"profit":"300"', '"pro\u0066it":"300"', '"login":5012345'] as $offset => $field) {
            $bad = $this->record($prefix.','.$field.'}', $offset);
            $this->expectRejection($bad, 'Duplicate top-level field', 1);
            $this->assertSame('DeadLettered', $this->handler->handle($bad));
        }
        $this->assertDatabaseCount('processed_events', 0);
        $this->assertSame(1, $this->primary->ledgerEntries()->count());
        $this->assertSame('10000.00000000', $this->primary->refresh()->balance);
        $this->assertSame('Applied', $this->handler->handle($this->record($valid, 3)));
        $this->assertSame('9970.00000000', $this->primary->refresh()->balance);
        Sleep::assertNeverSlept();
    }

    public function test_worker_correlates_retries_replays_and_poison_without_leaking_payloads_or_claiming_failed_commits(): void
    {
        $entries = [];
        Event::listen(MessageLogged::class, function (MessageLogged $entry) use (&$entries) {
            if (str_starts_with($entry->message, 'trade.')) {
                $entries[$entry->message][] = $entry->context;
            }
        });
        $this->failLedgerAttempts(1);
        $credit = TradeEvents::adjustment('123.456');
        $credit['comment'] = 'private terminal comment';
        $credit['event_id'] = strtoupper($credit['event_id']);
        $id = strtolower($credit['event_id']);
        $poison = $this->record(['event_id' => 'private invalid UUID'], 22);
        $this->expectRejection($poison, 'Expected an event_id UUID', 1);
        $failed = TradeEvents::open();

        $consumer = $this->mock(KafkaConsumer::class);
        $consumer->shouldReceive('subscribe')->once();
        $consumer->shouldReceive('consume')->times(4)->andReturn(
            $this->record($credit, 20), $this->record($credit, 21), $poison, $this->record($failed, 23)
        );
        $consumer->shouldReceive('getAssignment')->andReturn([]);
        $consumer->shouldReceive('commit')->times(4)->andReturnUsing(function (Message $message) {
            if ($message->offset === 23) {
                throw new RuntimeException('private broker detail');
            }
        });
        $consumer->shouldReceive('close')->once();
        $this->artisan('trades:consume')->assertFailed();

        $this->assertSame([$id], array_column($entries['trade.retry'], 'correlation_id'));
        $this->assertSame([$id, $failed['event_id']], array_column($entries['trade.applied'], 'correlation_id'));
        $this->assertSame([$id, $id, 'mt5.trade-events:3:22'], array_column($entries['trade.committed'], 'correlation_id'));
        $this->assertSame(['Applied', 'Duplicate', 'DeadLettered'], array_column($entries['trade.committed'], 'outcome'));
        $this->assertSame([20, 21, 22], array_column($entries['trade.committed'], 'offset'));
        $this->assertSame($failed['event_id'], $entries['trade.stopped'][0]['correlation_id']);
        $this->assertSame('commit', $entries['trade.stopped'][0]['stage']);
        foreach (['private', '5012345', '123.456', 'untrusted', 'EURUSD'] as $sensitive) {
            $this->assertStringNotContainsString($sensitive, json_encode($entries, JSON_THROW_ON_ERROR));
        }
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
        yield 'combined size just over the parser budget' => [7, 65530];
        yield 'oversized value' => [7, 3 * 1024 * 1024];
        yield 'combined size with large key' => [1024 * 1024, 1024 * 1024];
    }

    public function test_a_wide_json_record_is_rejected_before_decode_and_the_next_offset_can_advance(): void
    {
        // A wide array expands in memory even at a shallow JSON depth.
        $bad = $this->record('['.str_repeat('[],', 30000).'[]]', 1);
        $credit = $this->record(TradeEvents::adjustment('0.01'), 2);
        $consumer = $this->mock(KafkaConsumer::class);
        $consumer->shouldReceive('subscribe')->once();
        $consumer->shouldReceive('consume')->twice()->andReturn($bad, $credit);
        $consumer->shouldReceive('getAssignment')->andReturn([]);
        $this->publisher->shouldReceive('publish')->once()->globally()->ordered()
            ->withArgs(fn ($topic, $key, $value, $headers) => $topic === 'mt5.trade-events.dlq'
                && $key === '3:1' && ($headers['diagnostic'] ?? null) === 'oversized'
                && $headers['attempts'] === '1' && strlen($value) < 1024);
        $consumer->shouldReceive('commit')->once()->with($bad)->globally()->ordered();
        $consumer->shouldReceive('commit')->once()->with($credit)->globally()->ordered()
            ->andThrow(new RuntimeException('End of test'));
        $consumer->shouldReceive('close')->once();

        $this->artisan('trades:consume')->assertFailed();
        $this->assertSame('10000.01000000', $this->primary->refresh()->balance);
        Sleep::assertNeverSlept();
    }

    public function test_the_appendix_a1_open_applies_once_on_seeded_accounts(): void
    {
        $sample = $this->record([
            'event_id' => '8f14e45f-ceea-4f7a-9d1b-2a6c5e0b1a11',
            'event_type' => 'position.opened', 'occurred_at' => '2026-11-30T09:15:02.123Z',
            'login' => 5012345, 'position_id' => 99887766, 'symbol' => 'EURUSD', 'side' => 'buy',
            'volume' => '1.50', 'price' => '1.08432', 'profit' => '0.00', 'currency' => 'USD',
            'comment' => 'optional free text from the trading terminal',
        ]);
        $this->publisher->shouldNotReceive('publish');

        $this->assertSame('Applied', $this->handler->handle($sample));
        $this->seed();
        $this->assertSame('Duplicate', $this->handler->handle($sample));
        $this->assertSame(1, $this->primary->positions()->where('position_id', 99887766)->count());
        $this->assertDatabaseCount('processed_events', 1);
        $this->assertDatabaseCount('ledger_entries', 3);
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

    public function test_a_rejected_legacy_replay_does_not_cancel_or_repost_the_accepted_close(): void
    {
        $close = array_replace(TradeEvents::close(), ['comment' => str_repeat('x', 4097)]);
        $record = $this->record($close, 17);
        // Model a receipt saved under the old limits before its Kafka offset was committed.
        $accepted = app(TradeEventValidator::class)->parseStoredClose($record->key, $record->payload);
        $this->assertSame(TradeEventResult::Deferred, app(TradeEventProcessor::class)->apply($accepted, 3, 17));

        $this->expectRejection($record, 'Comment exceeds the size limit', 1);
        $this->assertSame('DeadLettered', $this->handler->handle($record));
        $this->assertDatabaseHas('pending_events', ['event_id' => $close['event_id']]);
        $this->assertSame('Applied', $this->handler->handle($this->record(TradeEvents::open(), 18)));
        $this->assertDatabaseCount('pending_events', 0);
        $this->assertSame(1, $this->primary->ledgerEntries()->where('event_id', $close['event_id'])->count());
        $this->assertSame('9987.65999999', $this->primary->refresh()->balance);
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

    public function test_recovery_retries_unsent_late_rejection_with_original_coordinates(): void
    {
        $delivered = $failures = [];
        Event::listen(MessageLogged::class, function (MessageLogged $entry) use (&$delivered, &$failures) {
            if ($entry->message === 'trade.deferred_dead_letter') {
                $delivered[] = $entry->context;
            } elseif ($entry->message === 'trade.deferred_delivery_failed') {
                $failures[] = $entry->context;
            }
        });
        $close = array_replace(TradeEvents::close(), ['side' => 'sell']);
        $early = $this->record($close, 17);
        $open = $this->record(TradeEvents::open(), 21);
        $this->assertSame('Deferred', $this->handler->handle($early));
        $this->assertSame('Applied', $this->handler->handle($open));
        $this->publisher->shouldReceive('publish')->once()->ordered()->andThrow(new RuntimeException('DLQ unavailable'));
        try {
            $this->handler->recoverRejectedCloses([3]);
            $this->fail('A failed delivery must stop the worker');
        } catch (RuntimeException $error) {
            $this->assertSame('DLQ unavailable', $error->getMessage());
        }
        $this->assertDatabaseHas('positions', ['position_id' => 456, 'closed_at' => null]);
        $this->assertDatabaseHas('pending_events', ['event_id' => $close['event_id'], 'dead_lettered_at' => null]);
        $this->assertSame([], $delivered);
        $this->assertSame([['correlation_id' => $close['event_id'], 'partition' => 3, 'offset' => 17]], $failures);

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
        $this->assertNull(DB::table('pending_events')->sole()->dead_lettered_at);
        $this->handler->recoverRejectedCloses([3]);
        $this->assertNotNull(DB::table('pending_events')->sole()->dead_lettered_at);
        $this->assertSame($failures, $delivered);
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

    public function test_worker_commits_the_open_before_trying_to_deliver_a_durable_rejection(): void
    {
        $close = array_replace(TradeEvents::close(), ['side' => 'sell']);
        $open = $this->record(TradeEvents::open(), 6);
        $this->assertSame('Deferred', $this->handler->handle($this->record($close, 5)));
        $consumer = $this->mock(KafkaConsumer::class);
        $consumer->shouldReceive('subscribe')->once();
        $consumer->shouldReceive('consume')->once()->andReturn($open);
        $consumer->shouldReceive('getAssignment')->andReturn([new TopicPartition('mt5.trade-events', 3)]);
        $consumer->shouldReceive('commit')->once()->with($open)->globally()->ordered();
        $this->publisher->shouldReceive('publish')->once()->globally()->ordered()
            ->andThrow(new RuntimeException('DLQ unavailable'));
        $consumer->shouldReceive('close')->once();

        $this->artisan('trades:consume')->assertFailed();
        $this->assertDatabaseHas('processed_events', ['event_id' => json_decode($open->payload)->event_id]);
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

    public function test_a_recovery_query_timeout_does_not_block_the_next_trade(): void
    {
        $close = array_replace(TradeEvents::close(), ['side' => 'sell']);
        $this->assertSame('Deferred', $this->handler->handle($this->record($close, 5)));
        $timeout = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$timeout) {
            if ($timeout && str_contains($sql, 'from "pending_events"') && str_contains($sql, '"dead_lettered_at" is null')) {
                $timeout = false;
                throw new \PDOException('recovery timeout', 57014);
            }
        });

        $this->assertSame('Applied', $this->handler->handle($this->record(TradeEvents::open(), 6)));
        $this->handler->recoverRejectedCloses([3]);
        $this->assertFalse($timeout);
        $this->assertNull(DB::table('pending_events')->sole()->dead_lettered_at);
        $this->assertSame('Applied', $this->handler->handle($this->record(TradeEvents::adjustment('1'), 7)));
        $this->publisher->shouldReceive('publish')->once();
        $this->idlePoll(3);
        $this->assertNotNull(DB::table('pending_events')->sole()->dead_lettered_at);
        $this->assertSame('10001.00000000', $this->primary->refresh()->balance);
    }

    public function test_recovery_shares_four_slots_across_partitions_and_rotates_beyond_four(): void
    {
        $delivered = [];
        $this->publisher->shouldReceive('publish')->times(8)
            ->andReturnUsing(function ($topic, $key, $value, $headers) use (&$delivered) {
                $delivered[] = [(int) $headers['source-partition'], (int) $headers['source-offset']];
            });
        foreach ([0, 1, 2, 3, 4, 5] as $partition) {
            foreach ([0, 1] as $sequence) {
                $close = $this->record(array_replace(TradeEvents::close(), ['side' => 'sell']), $partition * 1000000 + $sequence);
                $close->partition = $partition;
                $this->assertSame('Deferred', $this->handler->handle($close));
            }
        }
        $this->assertSame('Applied', $this->handler->handle($this->record(TradeEvents::open(), 3000002)));
        $this->handler->recoverRejectedCloses([0, 1, 2, 3, 4]);
        $this->assertSame([[0, 0], [1, 1000000], [2, 2000000], [3, 3000000]], $delivered);
        $this->handler->recoverRejectedCloses([4, 3, 2, 1, 0]);
        $this->assertSame([[4, 4000000], [0, 1], [1, 1000001], [2, 2000001]], array_slice($delivered, 4));
        $this->assertSame(8, DB::table('pending_events')->whereNotNull('dead_lettered_at')->count());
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
        $this->assertSame([], $delivered);
        $this->idlePoll(3);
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
