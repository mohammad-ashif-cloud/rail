<?php

namespace App\Domain\Providers\Data;

use App\Domain\Railway\Enums\LocationType;
use App\Domain\Railway\Enums\RunningStatus;
use App\Domain\Railway\Support\Geo;
use Carbon\CarbonImmutable;

/**
 * Normalised live status from a provider. The constructor discards values outside plausible
 * ranges rather than passing questionable data downstream.
 */
final readonly class ProviderLiveStatus
{
    public ?float $latitude;

    public ?float $longitude;

    public ?int $delayMinutes;

    public ?int $speedKmh;

    public ?float $distanceKm;

    /** @var list<array{code: string, km: float}> */
    public array $routeKm;

    /**
     * @param  LocationType  $locationType  basis of the coordinates as declared by the provider
     * @param  ?float  $distanceKm  reported distance travelled from the origin along the route
     * @param  list<array{code: string, km: float}>  $routeKm  route points around the train with their distance from
     *                                                         the origin, in route order
     * @param  ?CarbonImmutable  $nextScheduledArrival  the provider's current timetabled arrival at $nextStationCode
     */
    public function __construct(
        public string $trainNumber,
        public string $journeyDate,
        public CarbonImmutable $reportedAt,
        public RunningStatus $runningStatus,
        public LocationType $locationType,
        ?float $latitude = null,
        ?float $longitude = null,
        ?int $delayMinutes = null,
        ?int $speedKmh = null,
        public ?string $lastStationCode = null,
        public ?string $nextStationCode = null,
        public ?string $statusText = null,
        ?float $distanceKm = null,
        array $routeKm = [],
        public ?CarbonImmutable $nextScheduledArrival = null,
    ) {
        $valid = Geo::withinIndia($latitude, $longitude);
        $this->latitude = $valid ? $latitude : null;
        $this->longitude = $valid ? $longitude : null;
        $this->delayMinutes = ($delayMinutes !== null && $delayMinutes >= -180 && $delayMinutes <= 4320) ? $delayMinutes : null;
        $this->speedKmh = ($speedKmh !== null && $speedKmh >= 0 && $speedKmh <= 200) ? $speedKmh : null;
        $this->distanceKm = ($distanceKm !== null && $distanceKm >= 0 && $distanceKm <= 6000) ? $distanceKm : null;
        $this->routeKm = $this->distanceKm !== null ? $routeKm : [];
    }

    public function hasPosition(): bool
    {
        return $this->latitude !== null && $this->longitude !== null;
    }
}
