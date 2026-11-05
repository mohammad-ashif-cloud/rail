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

    /** @var list<array{code: string, sequence: int, actual_arrival: ?CarbonImmutable, actual_departure: ?CarbonImmutable, arrival_delay: ?int, departure_delay: ?int}> */
    public array $stationEvents;

    /** Clock skew allowed between an actual time and the report it came with. */
    private const EVENT_SKEW_MINUTES = 5;

    /**
     * @param  LocationType  $locationType  basis of the coordinates as declared by the provider
     * @param  ?float  $distanceKm  reported distance travelled from the origin along the route
     * @param  list<array{code: string, km: float}>  $routeKm  route points around the train with their distance from
     *                                                         the origin, in route order
     * @param  ?CarbonImmutable  $nextScheduledArrival  the provider's current timetabled arrival at $nextStationCode
     * @param  list<array<string, mixed>>  $stationEvents  actual times at stations already reached (never forecasts)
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
        array $stationEvents = [],
    ) {
        $valid = Geo::withinIndia($latitude, $longitude);
        $this->latitude = $valid ? $latitude : null;
        $this->longitude = $valid ? $longitude : null;
        $this->delayMinutes = ($delayMinutes !== null && $delayMinutes >= -180 && $delayMinutes <= 4320) ? $delayMinutes : null;
        $this->speedKmh = ($speedKmh !== null && $speedKmh >= 0 && $speedKmh <= 200) ? $speedKmh : null;
        $this->distanceKm = ($distanceKm !== null && $distanceKm >= 0 && $distanceKm <= 6000) ? $distanceKm : null;
        $this->routeKm = $this->distanceKm !== null ? $routeKm : [];
        $this->stationEvents = $this->plausibleEvents($stationEvents);
    }

    /**
     * Drops "actual" times later than the report itself (those can only be forecasts) and implausible delays.
     *
     * @param  list<array<string, mixed>>  $events
     * @return list<array{code: string, sequence: int, actual_arrival: ?CarbonImmutable, actual_departure: ?CarbonImmutable, arrival_delay: ?int, departure_delay: ?int}>
     */
    private function plausibleEvents(array $events): array
    {
        $latest = $this->reportedAt->addMinutes(self::EVENT_SKEW_MINUTES);
        $time = fn (mixed $t) => $t instanceof CarbonImmutable && $t->lessThanOrEqualTo($latest) ? $t : null;
        $delay = fn (mixed $d) => is_int($d) && $d >= -180 && $d <= 4320 ? $d : null;

        $valid = [];
        foreach ($events as $event) {
            $arrival = $time($event['actual_arrival'] ?? null);
            $departure = $time($event['actual_departure'] ?? null);
            if (($arrival === null && $departure === null) || ! is_string($event['code'] ?? null) || ! is_int($event['sequence'] ?? null)) {
                continue;
            }
            $valid[] = [
                'code' => $event['code'],
                'sequence' => $event['sequence'],
                'actual_arrival' => $arrival,
                'actual_departure' => $departure,
                'arrival_delay' => $arrival ? $delay($event['arrival_delay'] ?? null) : null,
                'departure_delay' => $departure ? $delay($event['departure_delay'] ?? null) : null,
            ];
        }

        return $valid;
    }

    public function hasPosition(): bool
    {
        return $this->latitude !== null && $this->longitude !== null;
    }
}
