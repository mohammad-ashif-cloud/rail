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

    /**
     * @param  LocationType  $locationType  basis of the coordinates as declared by the provider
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
    ) {
        $valid = Geo::withinIndia($latitude, $longitude);
        $this->latitude = $valid ? $latitude : null;
        $this->longitude = $valid ? $longitude : null;
        $this->delayMinutes = ($delayMinutes !== null && $delayMinutes >= -180 && $delayMinutes <= 4320) ? $delayMinutes : null;
        $this->speedKmh = ($speedKmh !== null && $speedKmh >= 0 && $speedKmh <= 200) ? $speedKmh : null;
    }

    public function hasPosition(): bool
    {
        return $this->latitude !== null && $this->longitude !== null;
    }
}
