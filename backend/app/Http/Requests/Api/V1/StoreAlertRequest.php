<?php

namespace App\Http\Requests\Api\V1;

use App\Domain\Railway\Enums\AlertType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAlertRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('station_code'))) {
            $this->merge(['station_code' => strtoupper(trim($this->input('station_code')))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'train_number' => ['required', 'string', 'regex:/^[0-9A-Z]{4,6}$/', 'exists:trains,train_number'],
            'alert_type' => ['required', Rule::enum(AlertType::class)],
            'threshold_minutes' => ['required_if:alert_type,delay_exceeds', 'nullable', 'integer', 'min:5', 'max:720'],
            'station_code' => ['required_if:alert_type,approaching_station', 'nullable', 'string', 'regex:/^[A-Z0-9]{1,8}$/', 'exists:stations,code'],
        ];
    }
}
