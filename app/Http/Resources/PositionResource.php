<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @property-read bool|null $comment_omitted */
class PositionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $data = $this->resource->only(['position_id', 'symbol', 'side', 'volume', 'open_price', 'profit', 'opened_at', 'comment']);
        if ($this->comment_omitted) {
            $data['comment_omitted'] = true;
        }

        return $data;
    }
}
