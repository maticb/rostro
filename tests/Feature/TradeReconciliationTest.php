<?php

namespace Tests\Feature;

use App\Events\PositionUpdated;
use App\Models\TradingAccount;
use App\Services\Trades\TradeEventProcessor;
use App\Services\Trades\TradeEventResult;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\TradeEvents;

class TradeReconciliationTest extends TradingTestCase
{
    private function deliver(array $event): TradeEventResult
    {
        return app(TradeEventProcessor::class)->process((string) $event['login'], json_encode($event, JSON_THROW_ON_ERROR));
    }

    public function test_mixed_book_and_complete_replay_match_the_ledger_and_account_reports(): void
    {
        $bob = TradingAccount::where('login', 5012347)->sole();
        $win = array_replace(TradeEvents::close(), ['profit' => '2.50000001']);
        $loss = array_replace(TradeEvents::close(), ['position_id' => 457, 'profit' => '-1.25000002']);
        $flat = array_replace(TradeEvents::close(), ['position_id' => 458, 'symbol' => 'XAUUSD', 'profit' => '0.00000000']);
        $other = array_replace(TradeEvents::close(), ['login' => $bob->login, 'profit' => '-7.12345678']);

        // Two owners share ticket 456. Three early closes must settle against their own opens.
        $batch = [
            $win, $loss, $other,
            array_replace(TradeEvents::open(), ['login' => $bob->login]),
            array_replace(TradeEvents::open(), ['position_id' => 457]),
            TradeEvents::open(),
            array_replace(TradeEvents::open(), ['position_id' => 458, 'symbol' => 'XAUUSD']),
            $flat,
        ];
        for ($i = 0; $i < 10; $i++) {
            $batch[] = TradeEvents::adjustment('0.00000003');
            $batch[] = TradeEvents::adjustment('-0.00000002');
        }

        Event::fake([PositionUpdated::class]);
        foreach ($batch as $index => $event) {
            $expected = $index < 3 ? TradeEventResult::Deferred : TradeEventResult::Applied;
            $this->assertSame($expected, $this->deliver($event));
        }
        foreach (array_reverse($batch) as $event) {
            $this->assertSame(TradeEventResult::Duplicate, $this->deliver($event));
        }

        $notifications = Event::dispatched(PositionUpdated::class)->map(fn (array $args) => $args[0]->eventId);
        $this->assertEqualsCanonicalizing(array_column($batch, 'event_id'), $notifications->all());
        $this->assertDatabaseCount('processed_events', count($batch));
        $this->assertDatabaseMissing('processed_events', ['applied_at' => null]);
        $this->assertDatabaseCount('pending_events', 0);
        $expectedPostings = collect($batch)->reject(fn (array $event) => $event['event_type'] === 'position.opened')
            ->pluck('profit', 'event_id')->sortKeys();
        $postings = DB::table('ledger_entries')->whereNotNull('event_id')->pluck('amount', 'event_id')->sortKeys();
        $this->assertSame($expectedPostings->all(), $postings->all());
        foreach ([$win, $loss, $flat, $other] as $close) {
            $owner = $close['login'] === $bob->login ? $bob : $this->primary;
            $position = $owner->positions()->where('position_id', $close['position_id'])->sole();
            $posting = $owner->ledgerEntries()->where('position_id', $position->position_id)->sole();
            $this->assertSame($close['event_id'], $posting->event_id);
            $this->assertSame($close['profit'], $posting->amount);
            $this->assertSame($posting->amount, $position->profit);
            $this->assertTrue($posting->occurred_at->equalTo($position->closed_at));
        }

        // Only close profits enter the reports. The twenty adjustments add 0.00000010 to Alice.
        $this->assertAccount($this->primary, '10001.25000009', [
            ['symbol' => 'EURUSD', 'trade_count' => 2, 'total_volume' => '3.00000000', 'realised_profit' => '1.24999999'],
            ['symbol' => 'XAUUSD', 'trade_count' => 1, 'total_volume' => '1.50000000', 'realised_profit' => '0.00000000'],
        ]);
        $this->assertAccount($bob, '4992.87654322', [
            ['symbol' => 'EURUSD', 'trade_count' => 1, 'total_volume' => '1.50000000', 'realised_profit' => '-7.12345678'],
        ]);
    }

    private function assertAccount(TradingAccount $account, string $balance, array $summary): void
    {
        $this->assertSame($balance, $account->refresh()->balance);
        $this->assertSame($balance, $account->ledgerEntries()->sum('amount'));
        Auth::forgetGuards();
        $this->withToken($account->user->createToken('test')->plainTextToken);
        $url = "/api/accounts/{$account->id}";
        $this->getJson($url)->assertOk()->assertJsonPath('data.balance', $balance);
        $this->getJson($url.'/summary?from=2026-11-30&to=2026-11-30')->assertOk()->assertExactJson(['data' => $summary]);
    }

    public function test_a_reused_uuid_cannot_redirect_a_posting_or_change_its_amount(): void
    {
        $credit = TradeEvents::adjustment('0.01');
        $bob = TradingAccount::where('login', 5012347)->sole();
        Event::fake([PositionUpdated::class]);
        $this->assertSame(TradeEventResult::Applied, $this->deliver($credit));
        foreach ([['profit' => '-100'], ['login' => $bob->login]] as $changes) {
            $this->assertSame(TradeEventResult::Duplicate, $this->deliver(array_replace($credit, $changes)));
        }

        Event::assertDispatchedTimes(PositionUpdated::class, 1);
        $this->assertDatabaseCount('processed_events', 1);
        $this->assertDatabaseCount('ledger_entries', 4);
        $this->assertSame('0.01000000', $this->primary->ledgerEntries()->where('event_id', $credit['event_id'])->sole()->amount);
        $this->assertAccount($this->primary, '10000.01000000', []);
        $this->assertAccount($bob, '5000.00000000', []);
    }

    public function test_failed_settlement_releases_the_open_claim_and_preserves_the_deferred_close_for_retry(): void
    {
        $open = TradeEvents::open();
        $close = TradeEvents::close();
        $this->assertSame(TradeEventResult::Deferred, $this->deliver($close));
        DB::statement("ALTER TABLE ledger_entries ADD CONSTRAINT fail_settlement CHECK (type <> 'position.closed')");
        try {
            $this->assertThrows(fn () => $this->deliver($open), QueryException::class, 'fail_settlement');
        } finally {
            DB::statement('ALTER TABLE ledger_entries DROP CONSTRAINT fail_settlement');
        }

        $this->assertDatabaseMissing('processed_events', ['event_id' => $open['event_id']]);
        $this->assertDatabaseHas('processed_events', ['event_id' => $close['event_id'], 'applied_at' => null]);
        $this->assertDatabaseHas('pending_events', ['event_id' => $close['event_id'], 'rejection_reason' => null]);
        $this->assertDatabaseMissing('positions', ['position_id' => 456]);
        $this->assertSame('10000.00000000', $this->primary->refresh()->balance);
        $this->assertSame(TradeEventResult::Applied, $this->deliver($open));
        $this->assertSame(TradeEventResult::Duplicate, $this->deliver($close));
        $this->assertSame(TradeEventResult::Duplicate, $this->deliver($open));
        $this->assertDatabaseCount('pending_events', 0);
        $this->assertSame(2, $this->primary->ledgerEntries()->count());
        $this->assertAccount($this->primary, '9987.65999999', [
            ['symbol' => 'EURUSD', 'trade_count' => 1, 'total_volume' => '1.50000000', 'realised_profit' => '-12.34000001'],
        ]);
    }
}
