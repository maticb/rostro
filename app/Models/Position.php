<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
