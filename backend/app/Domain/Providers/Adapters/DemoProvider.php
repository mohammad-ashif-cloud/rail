<?php

namespace App\Domain\Providers\Adapters;

use App\Domain\Providers\Contracts\RailwayDataProvider;
use App\Domain\Providers\Data\ProviderLiveStatus;
use App\Domain\Railway\Enums\LocationType;
use App\Domain\Railway\Support\RailwayClock;
use App\Domain\Tracking\Services\TimetableProjector;
use App\Domain\Trains\Models\Train;
use Carbon\CarbonImmutable;

/**
 * DEVELOPMENT ONLY. Exercises the tracking pipeline using timetable projections and labels
 * every result as demo data with LocationType::Scheduled. It never produces delays, speeds or
 * "reported" positions, and it is never configured when APP_ENV=production.
 */
class DemoProvider implements RailwayDataProvider
{
    public function __construct(private readonly TimetableProjector $projector) {}

    public function key(): string
    {
        return 'demo';
    }

    public function displayName(): string
    {
        return 'Demo provider (development only)';
    }

    public function isConfigured(): bool
    {
        return ! app()->isProduction() && (bool) config('railverse.providers.demo.enabled');
    }

    public function isDemo(): bool
    {
        return true;
    }

    public function capabilities(): array
    {
        return ['live_status'];
    }

    public function sourceNote(): ?string
    {
        return null; // the DEMO note is added wherever demo data is shown
    }

    public function liveStatus(string $trainNumber, CarbonImmutable $journeyDate): ?ProviderLiveStatus
    {
        $train = Train::query()->where('train_number', $trainNumber)->with('stops.station')->first();
        if ($train === null) {
            return null;
        }

        $now = RailwayClock::now();
        $projection = $this->projector->project($train, $journeyDate, $now);

        return new ProviderLiveStatus(
            trainNumber: $trainNumber,
            journeyDate: $journeyDate->format('Y-m-d'),
            reportedAt: $now,
            runningStatus: $projection->status,
            locationType: LocationType::Scheduled,
            latitude: $projection->latitude,
            longitude: $projection->longitude,
            lastStationCode: $projection->lastStop?->station?->code,
            nextStationCode: $projection->nextStop?->station?->code,
            statusText: 'Demo timetable projection',
        );
    }
}
