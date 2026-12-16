<?php

namespace App\Http\Controllers;

use App\Models\TradingAccount;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;

final class ChannelAuthController extends Controller
{
    public function __invoke(Request $request): array
    {
        $request->validate([
            'channel_name' => ['required', 'string', 'regex:/\Aprivate-accounts\.[1-9][0-9]{0,18}\z/'],
            'socket_id' => ['required', 'string', 'regex:/\A[0-9]{1,20}\.[0-9]{1,20}\z/'],
        ]);

        $broadcaster = Broadcast::connection('reverb');
        $broadcaster->channel('accounts.{account}',
            fn (User $user, TradingAccount $account) => $user->can('view', $account)
        );

        return $broadcaster->auth($request);
    }
}
