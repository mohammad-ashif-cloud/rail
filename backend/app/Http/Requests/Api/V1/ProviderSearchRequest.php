<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class ProviderSearchRequest extends FormRequest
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
            'q' => ['required', 'string', 'min:2', 'max:60', 'regex:/^[\pL\pN\s\-\.\'()\/&]+$/u'],
            'kind' => ['required', 'string', 'in:trains,stations'],
            'limit' => ['nullable', 'integer', 'in:5,10,20'],
        ];
    }
}
