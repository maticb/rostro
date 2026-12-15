<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PositionsRequest extends FormRequest
{
    public function validationData(): array
    {
        // Only a query parameter can opt into pricing. Preserve existing filter inputs.
        return $this->except('include_quotes') + $this->query->all();
    }

    public function rules(): array
    {
        return [
            'after' => ['sometimes', 'bail', 'required', 'string', 'regex:/\A[1-9][0-9]{0,18}\z/', 'integer'],
            'symbol' => ['sometimes', 'required', 'string', 'max:32', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._+-]*\z/'],
            'include_quotes' => ['sometimes', 'bail', 'required', 'string', 'in:0,1'],
        ];
    }
}
