<?php

namespace App\Domain\Railway\Enums;

/**
 * How a train position was obtained. Never present anything other than REPORTED as live data.
 */
enum LocationType: string
{
    /** Received from a verified railway data provider. */
    case Reported = 'reported';

    /** Calculated: timetable projection shifted by a provider-reported delay. */
    case Estimated = 'estimated';

    /** Derived purely from timetable information, assuming on-time running. */
    case Scheduled = 'scheduled';

    /** No reliable position available. */
    case Unknown = 'unknown';

    public function label(): string
    {
        return match ($this) {
            self::Reported => 'Reported by provider',
            self::Estimated => 'Estimated from reported delay',
            self::Scheduled => 'Timetable projection',
            self::Unknown => 'Position unknown',
        };
    }
}
