<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PositionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return $this->resource->only(['position_id', 'symbol', 'side', 'volume', 'open_price', 'profit', 'opened_at', 'comment']);
    }
}
