<?php

namespace App\Http\Requests\Api\V1;

use App\Domain\Railway\Support\RailwayClock;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

class JourneyDateRequest extends FormRequest
{
    /**
     * Any calendar date in a sane fixed range: past dates show archived data or the timetable, future dates
     * the timetable only (LiveStatusService decides by journey phase). Providers are only asked about
     * current journeys, so a wide range costs no provider calls.
     */
    public const EARLIEST = '2000-01-01';

    public const LATEST = '2099-12-31';

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.self::EARLIEST, 'before_or_equal:'.self::LATEST],
        ];
    }

    public function journeyDate(): CarbonImmutable
    {
        $date = $this->validated('date');

        return $date ? RailwayClock::journeyDate($date) : RailwayClock::today();
    }
}
