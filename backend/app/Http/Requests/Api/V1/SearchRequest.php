<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Shared search validation for trains and stations.
 */
class SearchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('q'))) {
            $this->merge(['q' => trim(preg_replace('/\s+/', ' ', $this->input('q')))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Letters, digits, spaces and a few punctuation marks used in Indian station/train names.
            'q' => ['required', 'string', 'min:2', 'max:60', 'regex:/^[\pL\pN\s\-\.\'()\/&]+$/u'],
            'type' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9\- ]+$/'],
            'state' => ['nullable', 'string', 'max:80', 'regex:/^[\pL\s\-&]+$/u'],
            'zone' => ['nullable', 'string', 'max:12', 'alpha_num'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return ['q.regex' => 'The search may only contain letters, numbers, spaces and basic punctuation.'];
    }
}
