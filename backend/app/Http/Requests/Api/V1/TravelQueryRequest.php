<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Seat availability and fare queries: boarding and destination station, journey date, class and quota.
 */
class TravelQueryRequest extends FormRequest
{
    /** Class and quota codes accepted by RailRadar (its parameter tables). */
    public const CLASSES = ['1A', '2A', '3A', '3E', 'CC', 'EC', 'EA', 'FC', 'SL', '2S', 'VS', 'CH', 'SH', 'VC', 'EV'];

    public const QUOTAS = ['GN', 'TQ', 'PT', 'LD', 'DF', 'FT', 'SS', 'YU', 'DP', 'HP', 'PH'];

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['from', 'to', 'class', 'quota'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => strtoupper(trim($this->input($field)))]);
            }
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'from' => ['required', 'string', 'regex:/^[A-Z0-9]{1,8}$/'],
            'to' => ['required', 'string', 'regex:/^[A-Z0-9]{1,8}$/', 'different:from'],
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.JourneyDateRequest::EARLIEST, 'before_or_equal:'.JourneyDateRequest::LATEST],
            'class' => ['required', 'string', 'in:'.implode(',', self::CLASSES)],
            'quota' => ['nullable', 'string', 'in:'.implode(',', self::QUOTAS)],
        ];
    }

    /** @return array{source: string, destination: string, journeyDate: string, classCode: string, quotaCode: string} */
    public function providerQuery(): array
    {
        return [
            'source' => $this->validated('from'),
            'destination' => $this->validated('to'),
            'journeyDate' => $this->validated('date'),
            'classCode' => $this->validated('class'),
            'quotaCode' => $this->validated('quota') ?? 'GN',
        ];
    }
}
