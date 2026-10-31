<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class RadarTrainsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'type' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9\- ]+$/'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:5000'],
        ];
    }
}
