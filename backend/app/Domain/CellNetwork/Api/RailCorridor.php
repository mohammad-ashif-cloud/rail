<?php

namespace App\Domain\CellNetwork\Api;

use App\Domain\CellNetwork\Regions\Region;
use App\Domain\Tracking\Services\RadarService;

/**
 * A band around the railway network inside a region: the straight connections between consecutive scheduled stops
 * (RadarService::network(), not surveyed track). Used to collect cells along railway lines first.
 */
final class RailCorridor
{
    private const KM_PER_DEG_LAT = 110.574;

    private const KM_PER_DEG_LNG = 111.32;

    /** @param  list<array{0: float, 1: float, 2: float, 3: float}>  $segments  [lat1, lng1, lat2, lng2] */
    public function __construct(private readonly array $segments, public readonly float $widthKm) {}

    public static function forRegion(Region $region, float $widthKm): self
    {
        $network = app(RadarService::class)->network();
        $b = $region->bbox;
        $padLat = $widthKm / self::KM_PER_DEG_LAT;
        $padLng = $widthKm / (self::KM_PER_DEG_LNG * cos(deg2rad($b['max_lat'])));
        $inside = fn (array $s) => $s[2] >= $b['min_lat'] - $padLat && $s[2] <= $b['max_lat'] + $padLat
            && $s[3] >= $b['min_lng'] - $padLng && $s[3] <= $b['max_lng'] + $padLng;

        $segments = [];
        foreach ($network['edges'] as [$a, $z]) {
            $sa = $network['stations'][$a];
            $sz = $network['stations'][$z];
            if ($inside($sa) || $inside($sz)) {
                $segments[] = [(float) $sa[2], (float) $sa[3], (float) $sz[2], (float) $sz[3]];
            }
        }

        return new self($segments, $widthKm);
    }

    public function segmentCount(): int
    {
        return count($this->segments);
    }

    /** True when any part of the box can lie within the corridor (centre distance minus half the diagonal). */
    public function touches(array $box): bool
    {
        $lat = ($box['min_lat'] + $box['max_lat']) / 2;
        $lng = ($box['min_lng'] + $box['max_lng']) / 2;
        $kx = self::KM_PER_DEG_LNG * cos(deg2rad($lat));
        $halfDiagonal = hypot(($box['max_lat'] - $box['min_lat']) * self::KM_PER_DEG_LAT, ($box['max_lng'] - $box['min_lng']) * $kx) / 2;

        foreach ($this->segments as [$lat1, $lng1, $lat2, $lng2]) {
            $ax = ($lng1 - $lng) * $kx;
            $ay = ($lat1 - $lat) * self::KM_PER_DEG_LAT;
            $dx = ($lng2 - $lng) * $kx - $ax;
            $dy = ($lat2 - $lat) * self::KM_PER_DEG_LAT - $ay;
            $len2 = $dx * $dx + $dy * $dy;
            $t = $len2 == 0.0 ? 0.0 : max(0.0, min(1.0, -($ax * $dx + $ay * $dy) / $len2));
            if (hypot($ax + $t * $dx, $ay + $t * $dy) <= $this->widthKm + $halfDiagonal) {
                return true;
            }
        }

        return false;
    }
}
