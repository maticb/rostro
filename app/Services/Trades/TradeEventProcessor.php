<?php

namespace App\Services\Trades;

use App\Events\PositionUpdated;
use App\Models\Position;
use App\Models\TradingAccount;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

final readonly class TradeEventProcessor
{
    public function __construct(private TradeEventValidator $validator) {}

    public function process(?string $key, ?string $json): TradeEventResult
    {
        return $this->apply($this->validator->parse($key, $json));
    }

    public function apply(TradeEvent $event, ?int $partition = null, ?int $offset = null): TradeEventResult
    {
        return DB::transaction(function () use ($event, $partition, $offset) {
            // All writers for a login take the same lock, even before a position exists.
            $account = TradingAccount::where('login', $event->login)->lockForUpdate()->first();
            if (! $account || $account->currency !== $event->currency) {
                throw new InvalidTradeEvent('Unknown login or account currency mismatch');
            }

            $claimed = DB::table('processed_events')->insertOrIgnore([
                'event_id' => $event->id,
                'event_type' => $event->type,
                'account_id' => $account->id,
                'position_id' => $event->positionId,
                'occurred_at' => $event->occurredAt->format('Y-m-d H:i:s.uP'),
            ]);
            if (! $claimed) {
                return TradeEventResult::Duplicate;
            }

            if ($event->type === TradeEvent::ADJUSTED) {
                $this->checkBalance($account, $event);
                $this->post($account, $event);
            } elseif ($event->type === TradeEvent::OPENED) {
                $this->open($account, $event);
            } else {
                $position = $account->positions()->where('position_id', $event->positionId)->first();
                if (! $position) {
                    $this->defer($account, $event, $partition, $offset);

                    return TradeEventResult::Deferred;
                }

                $this->close($account, $position, $event);
            }

            return TradeEventResult::Applied;
        });
    }

    private function open(TradingAccount $account, TradeEvent $event): void
    {
        if ($account->positions()->where('position_id', $event->positionId)->exists()) {
            throw new InvalidTradeEvent('Position already exists');
        }

        $position = $account->positions()->create([
            'position_id' => $event->positionId,
            'symbol' => $event->symbol,
            'side' => $event->side,
            'volume' => $event->volume,
            'open_price' => $event->price,
            'opened_at' => $event->occurredAt,
            'comment' => $event->comment,
        ]);
        $this->applied($account, $event);
        $this->settlePendingCloses($account, $position);
    }

    private function settlePendingCloses(TradingAccount $account, Position $position): void
    {
        // The account lock keeps this set stable. Earliest valid close wins, with UUID as a tie-breaker.
        $candidates = DB::table('pending_events')
            ->join('processed_events', 'processed_events.event_id', '=', 'pending_events.event_id')
            ->where('pending_events.account_id', $account->id)
            ->where('pending_events.position_id', $position->position_id)
            ->whereNull('rejection_reason')
            ->orderBy('processed_events.occurred_at')
            ->orderBy('pending_events.event_id')
            ->select('pending_events.event_id', 'pending_events.payload')
            ->cursor();

        foreach ($candidates as $candidate) {
            $pending = DB::table('pending_events')->where('event_id', $candidate->event_id);
            try {
                $close = $this->validator->parseStoredClose((string) $account->login, $candidate->payload);
                $this->close($account, $position, $close);
            } catch (InvalidTradeEvent $error) {
                $pending->update(['rejection_reason' => $error->getMessage()]);

                continue;
            }
            $pending->delete();
        }
    }

    private function defer(TradingAccount $account, TradeEvent $event, ?int $partition, ?int $offset): void
    {
        DB::table('pending_events')->insert([
            'event_id' => $event->id,
            'account_id' => $account->id,
            'position_id' => $event->positionId,
            'payload' => $event->toJson(),
            'source_partition' => $partition,
            'source_offset' => $offset,
        ]);
    }

    private function close(TradingAccount $account, Position $position, TradeEvent $event): void
    {
        if ($position->closed_at !== null) {
            throw new InvalidTradeEvent('Position already closed');
        }

        if ($event->currency !== $account->currency
            || $event->positionId !== $position->position_id
            || $event->symbol !== $position->symbol
            || $event->side !== $position->side
            || $event->volume !== $position->volume
            || $event->occurredAt < $position->opened_at) {
            throw new InvalidTradeEvent('Close does not match the open position');
        }

        $this->checkBalance($account, $event);
        $position->update([
            'closed_at' => $event->occurredAt,
            'close_price' => $event->price,
            'profit' => $event->profit,
        ]);
        $this->post($account, $event);
    }

    private function checkBalance(TradingAccount $account, TradeEvent $event): void
    {
        // Reject before any close writes. A PostgreSQL overflow would abort the matching open too.
        $balance = BigDecimal::of($account->balance)->plus($event->profit);
        if ($balance->abs()->isGreaterThan('9999999999999999.99999999')) {
            throw new InvalidTradeEvent('Balance exceeds NUMERIC(24,8)');
        }
    }

    private function post(TradingAccount $account, TradeEvent $event): void
    {
        // The ledger insert updates the balance in PostgreSQL, including for a zero-profit close.
        $account->ledgerEntries()->create([
            'event_id' => $event->id,
            'position_id' => $event->positionId,
            'type' => $event->type,
            'amount' => $event->profit,
            'occurred_at' => $event->occurredAt,
            'comment' => $event->comment,
        ]);
        $this->applied($account, $event);
    }

    private function applied(TradingAccount $account, TradeEvent $event): void
    {
        DB::table('processed_events')->where('event_id', $event->id)->update(['applied_at' => now()]);
        event(new PositionUpdated($account->id, $event->positionId, $event->id));
    }
}
