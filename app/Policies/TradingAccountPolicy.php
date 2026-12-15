<?php

namespace App\Policies;

use App\Models\TradingAccount;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class TradingAccountPolicy
{
    public function view(User $user, TradingAccount $account): Response
    {
        return $account->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }
}
