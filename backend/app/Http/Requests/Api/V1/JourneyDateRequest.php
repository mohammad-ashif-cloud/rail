<?php

namespace App\Http\Requests\Api\V1;

use App\Domain\Railway\Support\RailwayClock;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

class JourneyDateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $today = RailwayClock::today();

        return [
            'date' => [
                'nullable',
                'date_format:Y-m-d',
                'after_or_equal:'.$today->subDays(4)->format('Y-m-d'),
                'before_or_equal:'.$today->addDay()->format('Y-m-d'),
            ],
        ];
    }

    public function journeyDate(): CarbonImmutable
    {
        $date = $this->validated('date');

        return $date ? RailwayClock::journeyDate($date) : RailwayClock::today();
    }
}
