<?php

namespace App\Http\Controllers;

use App\Http\Requests\PositionsRequest;
use App\Http\Resources\AccountResource;
use App\Http\Resources\PositionResource;
use App\Models\TradingAccount;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AccountController extends Controller
{
    public function show(TradingAccount $account): AccountResource
    {
        return new AccountResource($account);
    }

    public function positions(PositionsRequest $request, TradingAccount $account): AnonymousResourceCollection
    {
        $positions = $account->positions()->whereNull('closed_at');

        if (($symbol = $request->validated('symbol')) !== null) {
            $positions->where('symbol', $symbol);
        }

        return PositionResource::collection($positions->orderBy('position_id')->get());
    }
}
