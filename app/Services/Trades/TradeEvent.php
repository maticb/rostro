<?php

namespace App\Services\Trades;

use Carbon\CarbonImmutable;

final readonly class TradeEvent
{
    public const int MAX_COMMENT_BYTES = 4096;

    public const string OPENED = 'position.opened';

    public const string CLOSED = 'position.closed';

    public const string ADJUSTED = 'balance.adjusted';

    public function __construct(
        public string $id,
        public string $type,
        public CarbonImmutable $occurredAt,
        public int $login,
        public string $currency,
        public string $profit,
        public ?string $comment,
        public ?int $positionId = null,
        public ?string $symbol = null,
        public ?string $side = null,
        public ?string $volume = null,
        public ?string $price = null,
    ) {}

    public function toJson(): string
    {
        return json_encode([
            'event_id' => $this->id,
            'event_type' => $this->type,
            'occurred_at' => $this->occurredAt->toISOString(),
            'login' => $this->login,
            'position_id' => $this->positionId,
            'symbol' => $this->symbol,
            'side' => $this->side,
            'volume' => $this->volume,
            'price' => $this->price,
            'profit' => $this->profit,
            'currency' => $this->currency,
            'comment' => $this->comment,
        ], JSON_THROW_ON_ERROR);
    }
}
