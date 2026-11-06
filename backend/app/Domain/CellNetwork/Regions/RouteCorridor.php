<?php

namespace App\Domain\CellNetwork\Regions;

use App\Domain\Crowd\Services\RouteLocator;
use App\Domain\Railway\Support\RailwayClock;
use App\Domain\Trains\Models\Train;

/**
 * A band of `widthKm` either side of a train's route (straight lines between its stations, the geometry RouteLocator
 * uses). Answers "which stored cells lie near this line", nothing about which cells a train uses.
 */
final class RouteCorridor
{
    /** @param  list<array{lat: float, lng: float, km: float, at: mixed}>  $vertices */
    private function __construct(private readonly array $vertices, public readonly float $widthKm, private readonly RouteLocator $locator) {}

    public static function forTrain(Train $train, float $widthKm): ?self
    {
        $locator = app(RouteLocator::class);
        $vertices = $locator->vertices($train, RailwayClock::today());

        return count($vertices) < 2 ? null : new self($vertices, $widthKm, $locator);
    }

    /** @return array{min_lat: float, max_lat: float, min_lng: float, max_lng: float} Box around the corridor, for the SQL prefilter. */
    public function bbox(): array
    {
        $lats = array_column($this->vertices, 'lat');
        $lngs = array_column($this->vertices, 'lng');
        $padLat = $this->widthKm / 110.574;
        $padLng = $this->widthKm / (111.32 * cos(deg2rad(max(array_map('abs', $lats)))));

        return ['min_lat' => min($lats) - $padLat, 'max_lat' => max($lats) + $padLat, 'min_lng' => min($lngs) - $padLng, 'max_lng' => max($lngs) + $padLng];
    }

    public function contains(float $lat, float $lng): bool
    {
        $at = $this->locator->locate($this->vertices, $lat, $lng);

        return $at !== null && $at['off_km'] <= $this->widthKm;
    }
}
