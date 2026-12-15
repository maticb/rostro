<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class SummaryRequest extends FormRequest
{
    public function validationData(): array
    {
        return $this->query->all();
    }

    public function rules(): array
    {
        // PHP accepts year zero, but PostgreSQL dates start at 0001 AD in this format.
        $date = ['bail', 'required', 'string', 'date_format:Y-m-d', 'not_regex:/^0000-/'];

        return ['from' => $date, 'to' => $date];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            // Valid YYYY-MM-DD values sort chronologically without reparsing either input.
            if ($validator->errors()->isEmpty() && $validator->getValue('from') > $validator->getValue('to')) {
                $validator->errors()->add('to', 'The end date must be on or after the start date.');
            }
        }];
    }

    public function startUtc(): string
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $this->validated('from'), 'UTC')->toIso8601String();
    }

    public function endUtcExclusive(): string
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $this->validated('to'), 'UTC')->addDay()->toIso8601String();
    }
}
