<?php

namespace App\Domain\Railway\Enums;

/**
 * How a train position was obtained. Never present anything other than REPORTED as live data.
 */
enum LocationType: string
{
    /**
     * An observed position: received from a railway data provider, or GPS shared by passengers on the train
     * (then always marked `basis: passengers` with the number of phones, see LiveStatusService).
     */
    case Reported = 'reported';

    /** Calculated from a provider report: the reported station (interpolated along the segment) or the timetable shifted by the reported delay. */
    case Estimated = 'estimated';

    /** Derived purely from timetable information, assuming on-time running. */
    case Scheduled = 'scheduled';

    /** No reliable position available. */
    case Unknown = 'unknown';

    public function label(): string
    {
        return match ($this) {
            self::Reported => 'Reported by provider',
            self::Estimated => 'Estimated from provider report',
            self::Scheduled => 'Timetable projection',
            self::Unknown => 'Position unknown',
        };
    }
}
