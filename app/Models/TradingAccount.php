<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $user_id
 * @property int $login
 * @property string $currency
 * @property-read string $balance
 */
#[Fillable(['login', 'currency'])]
class TradingAccount extends Model
{
    protected function casts(): array
    {
        return [
            'balance' => 'decimal:8',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<Position, $this> */
    public function positions(): HasMany
    {
        return $this->hasMany(Position::class, 'account_id');
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class, 'account_id');
    }

    public function resolveRouteBinding($value, $field = null)
    {
        if (! filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
            return null;
        }

        return parent::resolveRouteBinding($value, $field);
    }
}
