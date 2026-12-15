<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class LoginRequest extends FormRequest
{
    public function validationData(): array
    {
        // A credential present in the URL must fail required validation even if repeated in the body.
        return array_diff_key($this->getInputSource()->all(), $this->query->all());
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ];
    }
}
