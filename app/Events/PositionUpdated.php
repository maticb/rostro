<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class PositionUpdated implements ShouldBroadcastNow, ShouldDispatchAfterCommit, ShouldRescue
{
    public function __construct(
        public int $accountId,
        public string $eventId,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('accounts.'.$this->accountId);
    }

    public function broadcastWith(): array
    {
        // The channel is scoped to the account. Clients re-read through the authorised API.
        return [];
    }
}
