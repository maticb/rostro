<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $position_id
 * @property string $symbol
 * @property string $side
 * @property string $volume
 * @property string $open_price
 * @property string|null $close_price
 * @property string $profit
 * @property string|null $comment
 * @property CarbonImmutable $opened_at
 * @property CarbonImmutable|null $closed_at
 */
#[Fillable(['position_id', 'symbol', 'side', 'volume', 'open_price', 'close_price', 'profit', 'comment', 'opened_at', 'closed_at'])]
class Position extends Model
{
    protected $dateFormat = 'Y-m-d H:i:s.uP';

    protected function casts(): array
    {
        return [
            'volume' => 'decimal:8',
            'open_price' => 'decimal:8',
            'close_price' => 'decimal:8',
            'profit' => 'decimal:8',
            'opened_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(TradingAccount::class);
    }
}
