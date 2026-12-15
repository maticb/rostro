<?php

namespace Tests\Feature;

use App\Events\PositionUpdated;
use App\Models\TradingAccount;
use App\Services\Trades\InvalidTradeEvent;
use App\Services\Trades\TradeEventProcessor;
use App\Services\Trades\TradeEventResult;
use Illuminate\Broadcasting\Broadcasters\NullBroadcaster;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\TradeEvents;

class TradeEventProcessorTest extends TradingTestCase
{
    private array $updates = [];

    protected function setUp(): void
    {
        parent::setUp();
        Event::listen(PositionUpdated::class, function (PositionUpdated $update) {
            $this->updates[] = $update;
        });
    }

    private function process(array $event): TradeEventResult
    {
        return app(TradeEventProcessor::class)->process((string) $event['login'], json_encode($event, JSON_THROW_ON_ERROR));
    }

    private function assertReconciled(string $expected): void
    {
        $this->assertSame($expected, $this->primary->refresh()->balance);
        $this->assertSame($expected, $this->primary->ledgerEntries()->sum('amount'));
    }

    public function test_open_then_close_exactly_once_and_broadcast_only_after_commit(): void
    {
        $open = TradeEvents::open();
        $close = TradeEvents::close();
        DB::transaction(function () use ($open) {
            $this->assertSame(TradeEventResult::Applied, $this->process($open));
            $this->assertSame([], $this->updates);
        });
        $this->assertCount(1, $this->updates);
        $this->assertSame(TradeEventResult::Duplicate, $this->process($open));
        $this->assertReconciled('10000.00000000');

        $this->assertSame(TradeEventResult::Applied, $this->process($close));
        $this->assertSame(TradeEventResult::Duplicate, $this->process($close));
        $this->assertReconciled('9987.65999999');
        $position = $this->primary->positions()->where('position_id', 456)->sole();
        $this->assertSame('1.08432000', $position->open_price);
        $this->assertSame('1.08401000', $position->close_price);
        $this->assertSame('-12.34000001', $position->profit);
        $this->assertSame('<b>untrusted</b>', $position->comment);
        $this->assertSame('2026-11-30T09:15:02.123457Z', $position->closed_at->toISOString());
        $this->assertSame([$open['event_id'], $close['event_id']], array_column($this->updates, 'eventId'));
        $this->assertSame('private-accounts.'.$this->primary->id, $this->updates[1]->broadcastOn()->name);
        $this->assertSame([
            'account_id' => $this->primary->id,
            'position_id' => 456,
            'event_id' => $close['event_id'],
        ], $this->updates[1]->broadcastWith());
        $this->assertDatabaseHas('ledger_entries', ['event_id' => $close['event_id'], 'comment' => 'Closed']);
        $this->assertDatabaseCount('processed_events', 2);
    }

    public function test_early_close_survives_replay_and_is_scoped_to_its_account(): void
    {
        $close = TradeEvents::close();
        $open = TradeEvents::open();
        $this->assertSame(TradeEventResult::Deferred, $this->process($close));
        $this->assertSame(TradeEventResult::Duplicate, $this->process($close));
        $this->assertDatabaseCount('pending_events', 1);
        $this->assertDatabaseHas('processed_events', ['event_id' => $close['event_id'], 'applied_at' => null]);
        $this->assertSame([], $this->updates);
        $this->assertReconciled('10000.00000000');

        $other = array_replace(TradeEvents::open(), ['login' => 5012347]);
        $this->process($other);
        $this->assertDatabaseCount('pending_events', 1);
        $this->assertSame(TradeEventResult::Applied, $this->process($open));
        $this->assertDatabaseCount('pending_events', 0);
        $this->assertSame(0, DB::table('processed_events')->whereNull('applied_at')->count());
        $this->assertSame(TradeEventResult::Duplicate, $this->process($close));
        $this->assertSame(TradeEventResult::Duplicate, $this->process($open));
        $this->assertReconciled('9987.65999999');
        $bob = TradingAccount::where('login', 5012347)->sole();
        $this->assertSame('5000.00000000', $bob->balance);
        $this->assertNull($bob->positions()->where('position_id', 456)->sole()->closed_at);
        $this->assertSame([$other['event_id'], $open['event_id'], $close['event_id']], array_column($this->updates, 'eventId'));
    }

    public function test_a_close_accepted_before_the_size_limits_still_settles_without_losing_its_comment(): void
    {
        $close = TradeEvents::close();
        $this->assertSame(TradeEventResult::Deferred, $this->process($close));
        $legacy = str_repeat('x', 70000);
        $close['comment'] = $legacy;
        DB::table('pending_events')->where('event_id', $close['event_id'])
            ->update(['payload' => json_encode($close, JSON_THROW_ON_ERROR)]);

        $this->assertSame(TradeEventResult::Applied, $this->process(TradeEvents::open()));
        $this->assertDatabaseCount('pending_events', 0);
        $this->assertSame($legacy, $this->primary->ledgerEntries()->where('event_id', $close['event_id'])->sole()->comment);
        $this->assertReconciled('9987.65999999');
    }

    public function test_conflicting_pending_close_cannot_block_a_valid_open_or_later_close(): void
    {
        $bad = array_replace(TradeEvents::close(), ['side' => 'sell']);
        $this->process($bad);
        $this->process(TradeEvents::open());
        $this->assertDatabaseHas('positions', ['position_id' => 456, 'closed_at' => null]);
        $this->assertSame(1, DB::table('pending_events')->whereNotNull('rejection_reason')->count());
        $this->assertSame(TradeEventResult::Duplicate, $this->process($bad));
        $this->assertReconciled('10000.00000000');
        $this->process(TradeEvents::close());
        $this->assertReconciled('9987.65999999');
        $this->assertCount(2, $this->updates);
    }

    public function test_invalid_first_candidate_does_not_displace_a_matching_early_close(): void
    {
        $bad = array_replace(TradeEvents::close(), ['side' => 'sell']);
        $good = array_replace(TradeEvents::close(), ['occurred_at' => '2026-11-30T09:15:03Z']);
        $open = TradeEvents::open();

        foreach ([$bad, $good] as $close) {
            $this->assertSame(TradeEventResult::Deferred, $this->process($close));
            $this->assertSame(TradeEventResult::Duplicate, $this->process($close));
        }
        $this->assertDatabaseCount('pending_events', 2);
        $this->assertSame(TradeEventResult::Applied, $this->process($open));
        $this->assertDatabaseCount('pending_events', 1);
        $this->assertDatabaseHas('pending_events', [
            'event_id' => $bad['event_id'], 'rejection_reason' => 'Close does not match the open position',
        ]);
        $this->assertDatabaseHas('processed_events', ['event_id' => $bad['event_id'], 'applied_at' => null]);
        $this->assertDatabaseHas('ledger_entries', ['event_id' => $good['event_id']]);
        $this->assertSame([$open['event_id'], $good['event_id']], array_column($this->updates, 'eventId'));
        $this->assertReconciled('9987.65999999');
    }

    public function test_competing_closes_settle_once_by_event_time_then_uuid(): void
    {
        $later = array_replace(TradeEvents::close(), [
            'event_id' => 'aaaaaaaa-0000-4000-8000-000000000001',
            'occurred_at' => '2026-11-30T09:15:02.123458Z', 'profit' => '40',
        ]);
        $tie = array_replace(TradeEvents::close(), [
            'event_id' => 'aaaaaaaa-0000-4000-8000-000000000003', 'profit' => '30',
        ]);
        $winner = array_replace(TradeEvents::close(), [
            'event_id' => 'aaaaaaaa-0000-4000-8000-000000000002', 'profit' => '20',
        ]);
        foreach ([$later, $tie, $winner] as $close) {
            $this->assertSame(TradeEventResult::Deferred, $this->process($close));
        }
        $this->process(TradeEvents::open());

        $this->assertDatabaseHas('ledger_entries', ['event_id' => $winner['event_id']]);
        $this->assertDatabaseCount('pending_events', 2);
        foreach ([$later, $tie] as $other) {
            $this->assertDatabaseHas('pending_events', [
                'event_id' => $other['event_id'], 'rejection_reason' => 'Position already closed',
            ]);
            $this->assertSame(TradeEventResult::Duplicate, $this->process($other));
        }
        $this->assertSame(TradeEventResult::Duplicate, $this->process($winner));
        $this->assertCount(2, $this->updates);
        $this->assertSame(2, $this->primary->ledgerEntries()->count());
        $this->assertReconciled('10020.00000000');
    }

    public function test_unknown_fields_are_ignored_in_both_arrival_orders(): void
    {
        $close = TradeEvents::close() + ['extension' => ['untrusted' => "\0"]];
        $this->assertSame(TradeEventResult::Deferred, $this->process($close));
        $payload = json_decode(DB::table('pending_events')->sole()->payload, true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('extension', $payload);
        $this->assertSame('2026-11-30T09:15:02.123457Z', $payload['occurred_at']);
        $this->assertSame('-12.34000001', $payload['profit']);
        $this->process(TradeEvents::open());

        $this->process(array_replace(TradeEvents::open(), ['position_id' => 457]));
        $direct = array_replace($close, ['position_id' => 457, 'event_id' => TradeEvents::close()['event_id']]);
        $this->assertSame(TradeEventResult::Applied, $this->process($direct));
        $this->assertDatabaseCount('pending_events', 0);
        $this->assertReconciled('9975.31999998');
    }

    public function test_failed_broadcasts_are_reported_without_failing_committed_trades(): void
    {
        Exceptions::fake();
        $broadcaster = new class extends NullBroadcaster
        {
            public array $attempts = [];

            public function broadcast(array $channels, $event, array $payload = []): void
            {
                $this->attempts[] = $payload['event_id'];
                throw new RuntimeException('Simulated broadcast failure');
            }
        };
        config(['broadcasting.default' => 'failing', 'broadcasting.connections.failing' => ['driver' => 'failing']]);
        Broadcast::extend('failing', fn () => $broadcaster);

        $close = TradeEvents::close();
        $open = TradeEvents::open();
        $this->assertSame(TradeEventResult::Deferred, $this->process($close));
        $this->assertSame(TradeEventResult::Applied, $this->process($open));
        $this->assertSame(TradeEventResult::Duplicate, $this->process($open));
        $this->assertSame(TradeEventResult::Duplicate, $this->process($close));
        $this->assertSame([$open['event_id'], $close['event_id']], $broadcaster->attempts);
        Exceptions::assertReported(RuntimeException::class);
        Exceptions::assertReportedCount(2);
        $this->assertSame(2, $this->primary->ledgerEntries()->count());
        $this->assertReconciled('9987.65999999');
    }

    public function test_adjustments_allow_signed_decimal_strings_and_do_not_create_positions(): void
    {
        $credit = TradeEvents::adjustment('0.00000001');
        $debit = TradeEvents::adjustment('-0.20') + ['position_id' => null, 'side' => null, 'symbol' => null];
        $this->process($credit);
        $this->assertSame(TradeEventResult::Duplicate, $this->process($credit));
        $this->process($debit);
        $this->assertReconciled('9999.80000001');
        $this->assertSame(2, $this->primary->positions()->count());
        $this->assertCount(2, $this->updates);
        $this->assertNull($this->updates[0]->positionId);
    }

    public function test_outer_rollback_preserves_the_pending_close_and_discards_both_broadcasts(): void
    {
        $close = TradeEvents::close();
        $open = TradeEvents::open();
        $this->process($close);

        DB::beginTransaction();
        try {
            $this->process($open);
            $this->assertReconciled('9987.65999999');
            $this->assertDatabaseCount('pending_events', 0);
            $this->assertSame([], $this->updates);
        } finally {
            DB::rollBack();
        }

        $this->assertReconciled('10000.00000000');
        $this->assertDatabaseHas('pending_events', ['event_id' => $close['event_id']]);
        $this->assertDatabaseMissing('positions', ['position_id' => 456]);
        $this->assertSame(TradeEventResult::Applied, $this->process($open));
        $this->assertReconciled('9987.65999999');
        $this->assertSame([$open['event_id'], $close['event_id']], array_column($this->updates, 'eventId'));
    }

    public static function balanceLimits(): iterable
    {
        yield 'upper limit' => ['9999999999999999.99999999', '0.00000001', '-1', '9999999999999998.99999999'];
        yield 'lower limit' => ['-9999999999999999.99999999', '-0.00000001', '1', '-9999999999999998.99999999'];
    }

    #[DataProvider('balanceLimits')]
    public function test_deferred_overflow_preserves_the_open_and_allows_a_later_close(
        string $limit, string $overflow, string $correction, string $expected
    ): void {
        $this->process(TradeEvents::adjustment('-10000'));
        $this->process(TradeEvents::adjustment($limit));
        $this->updates = [];
        $bad = array_replace(TradeEvents::close(), ['profit' => $overflow]);
        $open = TradeEvents::open();
        $this->assertSame(TradeEventResult::Deferred, $this->process($bad));
        $this->assertSame(TradeEventResult::Applied, $this->process($open));
        $this->assertSame(TradeEventResult::Duplicate, $this->process($bad));
        $this->assertDatabaseHas('positions', ['position_id' => 456, 'closed_at' => null, 'close_price' => null]);
        $this->assertDatabaseHas('pending_events', [
            'event_id' => $bad['event_id'], 'rejection_reason' => 'Balance exceeds NUMERIC(24,8)',
        ]);
        $this->assertDatabaseMissing('ledger_entries', ['event_id' => $bad['event_id']]);
        $this->assertSame([$open['event_id']], array_column($this->updates, 'eventId'));
        $this->assertReconciled($limit);

        $good = array_replace(TradeEvents::close(), ['profit' => $correction]);
        $this->assertSame(TradeEventResult::Applied, $this->process($good));
        $this->assertReconciled($expected);
    }

    public function test_balance_overflow_cannot_commit_a_partial_adjustment(): void
    {
        $credit = TradeEvents::adjustment('9999999999999999.99999999');
        try {
            $this->process($credit);
            $this->fail('Expected a permanent balance range failure');
        } catch (InvalidTradeEvent $error) {
            $this->assertSame('Balance exceeds NUMERIC(24,8)', $error->getMessage());
        }

        $this->assertReconciled('10000.00000000');
        $this->assertDatabaseCount('processed_events', 0);
        $this->assertDatabaseMissing('ledger_entries', ['event_id' => $credit['event_id']]);
        $this->assertSame([], $this->updates);
    }

    public static function invalidTransitions(): iterable
    {
        yield 'unknown login' => [[], TradeEvents::adjustment('1'), ['login' => 777]];
        yield 'wrong currency' => [[], TradeEvents::adjustment('1'), ['currency' => 'EUR']];
        yield 'second open' => [[TradeEvents::open()], TradeEvents::open(), []];
        yield 'direct close overflow' => [[TradeEvents::open()], TradeEvents::close(), ['profit' => '9999999999999999.99999999']];
        yield 'second close' => [[TradeEvents::open(), TradeEvents::close()], TradeEvents::close(), []];
        foreach (['side' => 'sell', 'volume' => '1.49', 'symbol' => 'ETHUSD', 'occurred_at' => '2026-11-30T09:15:02.123455Z'] as $field => $value) {
            yield $field => [[TradeEvents::open()], TradeEvents::close(), [$field => $value]];
        }
    }

    #[DataProvider('invalidTransitions')]
    public function test_invalid_transition_rolls_back_the_claim(array $setup, array $event, array $changes): void
    {
        foreach ($setup as $previous) {
            $this->process($previous);
        }
        $balance = $this->primary->refresh()->balance;
        $before = count($this->updates);
        try {
            $this->process(array_replace($event, $changes));
            $this->fail('Invalid event was accepted');
        } catch (InvalidTradeEvent) {
            $this->assertDatabaseMissing('processed_events', ['event_id' => $event['event_id']]);
            $this->assertSame($before, count($this->updates));
            $this->assertReconciled($balance);
        }
    }

    public function test_ledger_failure_rolls_back_the_close_and_allows_replay(): void
    {
        $open = TradeEvents::open();
        $close = TradeEvents::close();
        $this->process($open);
        DB::statement("ALTER TABLE ledger_entries ADD CONSTRAINT simulated_failure CHECK (type <> 'position.closed')");
        try {
            $this->process($close);
            $this->fail('Expected ledger insert to fail');
        } catch (QueryException $error) {
            $this->assertSame('23514', $error->getCode());
        } finally {
            DB::statement('ALTER TABLE ledger_entries DROP CONSTRAINT simulated_failure');
        }

        $this->assertReconciled('10000.00000000');
        $this->assertDatabaseMissing('processed_events', ['event_id' => $close['event_id']]);
        $this->assertDatabaseHas('positions', ['position_id' => 456, 'closed_at' => null]);
        $this->assertCount(1, $this->updates);
        $this->assertSame(TradeEventResult::Applied, $this->process($close));
        $this->assertReconciled('9987.65999999');
    }
}
