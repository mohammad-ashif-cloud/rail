<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class StoreSavedTrainRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'train_number' => ['required', 'string', 'regex:/^[0-9A-Z]{4,6}$/', 'exists:trains,train_number'],
            'label' => ['nullable', 'string', 'max:80'],
        ];
    }
}
