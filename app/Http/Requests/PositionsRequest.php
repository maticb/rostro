<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PositionsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'symbol' => ['sometimes', 'required', 'string', 'max:32', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._+-]*\z/'],
        ];
    }
}
