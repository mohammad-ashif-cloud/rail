<?php

namespace App\Http\Requests\Api\V1;

/**
 * Trains between two stations from the provider's current timetable, optionally for one date and with
 * live status at the origin.
 */
class CurrentBetweenRequest extends RoutesBetweenRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.JourneyDateRequest::EARLIEST, 'before_or_equal:'.JourneyDateRequest::LATEST],
            'live' => ['nullable', 'boolean'],
        ];
    }

    /** @return array{date?: string, live?: bool} */
    public function options(): array
    {
        return array_filter([
            'date' => $this->validated('date'),
            'live' => $this->boolean('live') ?: null,
        ], fn ($v) => $v !== null);
    }
}
