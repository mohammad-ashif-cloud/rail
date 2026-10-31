<?php

namespace App\Domain\Railway\Support;

final class Geo
{
    /** Generous bounding box around India, used to reject implausible provider coordinates. */
    public const INDIA_BOUNDS = ['min_lat' => 5.0, 'max_lat' => 38.0, 'min_lng' => 67.0, 'max_lng' => 98.5];

    public static function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * $r * asin(min(1.0, sqrt($a)));
    }

    public static function withinIndia(?float $lat, ?float $lng): bool
    {
        if ($lat === null || $lng === null) {
            return false;
        }
        $b = self::INDIA_BOUNDS;

        return $lat >= $b['min_lat'] && $lat <= $b['max_lat'] && $lng >= $b['min_lng'] && $lng <= $b['max_lng'];
    }
}
