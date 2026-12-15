<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PositionSummaryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'symbol' => $this->symbol,
            'trade_count' => (int) $this->trade_count,
            'total_volume' => $this->total_volume,
            'realised_profit' => $this->realised_profit,
        ];
    }
}
