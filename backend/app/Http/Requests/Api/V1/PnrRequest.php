<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A PNR comes in the request body (never the URL) so it stays out of access logs.
 */
class PnrRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('pnr'))) {
            $this->merge(['pnr' => preg_replace('/[\s-]+/', '', $this->input('pnr'))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['pnr' => ['required', 'string', 'regex:/^\d{10}$/']];
    }

    public function messages(): array
    {
        return ['pnr.regex' => 'A PNR is a 10-digit number.'];
    }
}
