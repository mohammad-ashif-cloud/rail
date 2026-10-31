<?php

namespace App\Domain\Tracking\Data;

use App\Domain\Railway\Enums\RunningStatus;
use App\Domain\Routes\Models\TrainRoute;
use Carbon\CarbonImmutable;

/**
 * Where the timetable says a train should be at a given instant.
 */
final readonly class ProjectedPosition
{
    public function __construct(
        public RunningStatus $status,
        public ?float $latitude,
        public ?float $longitude,
        public ?TrainRoute $lastStop,
        public ?TrainRoute $nextStop,
        public ?CarbonImmutable $nextStopScheduledArrival,
        public ?float $progressPercent,
        public ?CarbonImmutable $scheduledDeparture,
        public ?CarbonImmutable $scheduledArrival,
    ) {}

    public function hasPosition(): bool
    {
        return $this->latitude !== null && $this->longitude !== null;
    }
}
