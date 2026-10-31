<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class RoutesBetweenRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'from' => is_string($this->input('from')) ? strtoupper(trim($this->input('from'))) : $this->input('from'),
            'to' => is_string($this->input('to')) ? strtoupper(trim($this->input('to'))) : $this->input('to'),
        ]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'from' => ['required', 'string', 'regex:/^[A-Z0-9]{1,8}$/'],
            'to' => ['required', 'string', 'regex:/^[A-Z0-9]{1,8}$/', 'different:from'],
        ];
    }
}
