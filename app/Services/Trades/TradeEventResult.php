<?php

namespace App\Services\Trades;

enum TradeEventResult
{
    case Applied;
    case Duplicate;
    case Deferred;
}
