<?php

namespace App\Domain\Crowd\Services;

use App\Domain\Tracking\Services\TimetableProjector;
use App\Domain\Trains\Models\Train;
use Carbon\CarbonImmutable;

/**
 * Places a GPS point on a train's route: distance along it, distance from it, and the scheduled time at that point.
 * The route is the straight line between consecutive stations with coordinates (pass-through points included), the
 * same geometry the website draws when no track geometry is available.
 */
class RouteLocator
{
    private const EARTH_KM = 6371.0;

    private const KM_PER_DEG_LAT = 110.574;

    private const KM_PER_DEG_LNG_EQUATOR = 111.32;

    public function __construct(private readonly TimetableProjector $projector) {}

    /**
     * @return list<array{lat: float, lng: float, km: float, at: ?CarbonImmutable}>
     */
    public function vertices(Train $train, CarbonImmutable $journeyDate): array
    {
        $stops = $train->relationLoaded('stops') ? $train->stops : $train->stops()->with('station')->get();
        $vertices = [];
        foreach ($this->projector->timeline($stops, $journeyDate) as $row) {
            $station = $row['stop']->station;
            if ($station?->latitude === null || $station->longitude === null) {
                continue;
            }
            $previous = $vertices[count($vertices) - 1] ?? null;
            $vertices[] = [
                'lat' => (float) $station->latitude,
                'lng' => (float) $station->longitude,
                'km' => $previous ? $previous['km'] + $this->distanceKm($previous['lat'], $previous['lng'], (float) $station->latitude, (float) $station->longitude) : 0.0,
                'at' => $row['departure'] ?? $row['arrival'],
            ];
        }

        return $vertices;
    }

    /**
     * @param  list<array{lat: float, lng: float, km: float, at: ?CarbonImmutable}>  $vertices
     * @return array{along_km: float, off_km: float, scheduled_at: ?CarbonImmutable}|null
     */
    public function locate(array $vertices, float $lat, float $lng): ?array
    {
        if (count($vertices) < 2) {
            return null;
        }
        $kx = self::KM_PER_DEG_LNG_EQUATOR * cos(deg2rad($lat));
        $best = null;
        for ($i = 0; $i < count($vertices) - 1; $i++) {
            $a = $vertices[$i];
            $b = $vertices[$i + 1];
            // Local flat projection around the point: accurate to metres over one segment.
            $ax = ($a['lng'] - $lng) * $kx;
            $ay = ($a['lat'] - $lat) * self::KM_PER_DEG_LAT;
            $dx = ($b['lng'] - $lng) * $kx - $ax;
            $dy = ($b['lat'] - $lat) * self::KM_PER_DEG_LAT - $ay;
            $len2 = $dx * $dx + $dy * $dy;
            $t = $len2 == 0.0 ? 0.0 : max(0.0, min(1.0, -($ax * $dx + $ay * $dy) / $len2));
            $off = hypot($ax + $t * $dx, $ay + $t * $dy);
            if ($best === null || $off < $best['off_km']) {
                $best = ['i' => $i, 't' => $t, 'off_km' => $off];
            }
        }
        $a = $vertices[$best['i']];
        $b = $vertices[$best['i'] + 1];

        return [
            'along_km' => $a['km'] + $best['t'] * ($b['km'] - $a['km']),
            'off_km' => $best['off_km'],
            'scheduled_at' => $this->interpolate($a['at'], $b['at'], $best['t']),
        ];
    }

    private function interpolate(?CarbonImmutable $from, ?CarbonImmutable $to, float $t): ?CarbonImmutable
    {
        if ($from === null || $to === null) {
            return $from ?? $to;
        }

        return $from->addSeconds((int) round(($to->getTimestamp() - $from->getTimestamp()) * $t));
    }

    private function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $h = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * self::EARTH_KM * asin(min(1.0, sqrt($h)));
    }
}
