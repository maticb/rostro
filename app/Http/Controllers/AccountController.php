<?php

namespace App\Http\Controllers;

use App\Http\Requests\PositionsRequest;
use App\Http\Requests\SummaryRequest;
use App\Http\Resources\AccountResource;
use App\Http\Resources\PositionResource;
use App\Http\Resources\PositionSummaryResource;
use App\Models\TradingAccount;
use App\Services\Pricing\PositionQuotes;
use App\Services\Trades\TradeEvent;
use App\Support\Operations;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AccountController extends Controller
{
    private const int PAGE_SIZE = 100;

    public function show(TradingAccount $account): AccountResource
    {
        return new AccountResource($account);
    }

    public function summary(SummaryRequest $request, TradingAccount $account): AnonymousResourceCollection
    {
        $from = $request->startUtc();
        $until = $request->endUtcExclusive();
        $start = hrtime(true);
        $rows = $account->positions()->toBase()
            ->whereNotNull('closed_at')
            ->where('closed_at', '>=', $from->toIso8601String())
            ->where('closed_at', '<', $until->toIso8601String())
            ->select('symbol')
            ->selectRaw('COUNT(*) AS trade_count, SUM(volume) AS total_volume, SUM(profit) AS realised_profit')
            ->groupBy('symbol')
            ->orderBy('symbol')
            ->get();

        Operations::log('api.summary', [
            'request_id' => $request->attributes->get('request_id'),
            'days' => $from->diff($until)->days,
            'groups' => $rows->count(),
            'duration_ms' => round((hrtime(true) - $start) / 1_000_000, 3),
        ]);

        return PositionSummaryResource::collection($rows);
    }

    public function positions(
        PositionsRequest $request,
        TradingAccount $account,
        PositionQuotes $quotes,
    ): AnonymousResourceCollection {
        // Bound legacy comments in PostgreSQL before hydrating the page in PHP.
        $positions = $account->positions()->whereNull('closed_at')
            ->select(['position_id', 'symbol', 'side', 'volume', 'open_price', 'profit', 'opened_at'])
            ->selectRaw('CASE WHEN octet_length(comment) <= ? THEN comment END AS comment,
                         octet_length(comment) > ? AS comment_omitted',
                [TradeEvent::MAX_COMMENT_BYTES, TradeEvent::MAX_COMMENT_BYTES]);

        if (($symbol = $request->validated('symbol')) !== null) {
            $positions->where('symbol', $symbol);
        }

        if (($after = $request->validated('after')) !== null) {
            $positions->where('position_id', '>', $after);
        }

        $page = $positions->orderBy('position_id')->limit(self::PAGE_SIZE + 1)->get();
        $additional = [];
        if ($page->count() > self::PAGE_SIZE) {
            $page->pop();
            $additional['next_after'] = (string) $page->last()->position_id;
        }

        if ($request->validated('include_quotes') === '1') {
            $additional['quotes'] = $quotes->forSymbols($page->pluck('symbol')->all());
        }

        return PositionResource::collection($page)->additional($additional);
    }
}
