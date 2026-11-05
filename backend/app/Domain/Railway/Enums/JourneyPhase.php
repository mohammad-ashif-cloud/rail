<?php

namespace App\Domain\Railway\Enums;

/**
 * Where a journey date sits relative to now. Decides which data may be shown for it:
 * providers are only asked about current journeys, past journeys use archived observations only,
 * and future journeys only ever show the timetable.
 */
enum JourneyPhase: string
{
    case Past = 'past';
    case Current = 'current';
    case Future = 'future';

    public function label(): string
    {
        return match ($this) {
            self::Past => 'Historical journey',
            self::Current => 'Current journey',
            self::Future => 'Scheduled journey',
        };
    }
}
