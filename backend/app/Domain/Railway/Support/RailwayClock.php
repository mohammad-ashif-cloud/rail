<?php

namespace App\Domain\Railway\Support;

use Carbon\CarbonImmutable;

/**
 * Conversions between Indian railway local time (timetables, journey dates) and UTC (storage).
 */
final class RailwayClock
{
    public static function timezone(): string
    {
        return config('railverse.timezone', 'Asia/Kolkata');
    }

    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }

    /** Today's date on the railway (local) calendar. */
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone())->startOfDay();
    }

    /** Parse a Y-m-d journey date as local midnight. */
    public static function journeyDate(string $date): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('Y-m-d H:i:s', $date.' 00:00:00', self::timezone());
    }

    /**
     * Absolute UTC instant for a timetable time on day $dayOffset (1 = journey date).
     */
    public static function at(CarbonImmutable $journeyDate, int $dayOffset, string $time): CarbonImmutable
    {
        [$h, $m, $s] = array_map('intval', array_pad(explode(':', $time), 3, 0));

        return $journeyDate->setTimezone(self::timezone())
            ->startOfDay()
            ->addDays(max(0, $dayOffset - 1))
            ->setTime($h, $m, $s)
            ->utc();
    }

    /** Format a UTC instant as an ISO-8601 string in railway local time. */
    public static function local(?CarbonImmutable $instant): ?string
    {
        return $instant?->setTimezone(self::timezone())->toIso8601String();
    }
}
