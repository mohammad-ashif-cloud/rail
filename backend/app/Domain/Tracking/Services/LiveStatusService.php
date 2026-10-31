<?php

namespace App\Domain\Tracking\Services;

use App\Domain\Providers\Services\ProviderManager;
use App\Domain\Railway\Enums\LocationType;
use App\Domain\Railway\Enums\RunningStatus;
use App\Domain\Railway\Support\RailwayClock;
use App\Domain\Routes\Models\TrainRoute;
use App\Domain\Stations\Models\Station;
use App\Domain\Tracking\Data\ProjectedPosition;
use App\Domain\Tracking\Models\TrainJourney;
use App\Domain\Tracking\Models\TrainLiveStatus;
use App\Domain\Trains\Models\Train;
use Carbon\CarbonImmutable;

/**
 * Builds the tracking view for one train journey, preferring provider data, then stored
 * observations, then a clearly-labelled timetable projection.
 */
class LiveStatusService
{
    private const RELATIONS = ['provider', 'lastStation', 'nextStation', 'journey'];

    public function __construct(
        private readonly ProviderManager $providers,
        private readonly JourneyRecorder $recorder,
        private readonly TimetableProjector $projector,
        private readonly FreshnessEvaluator $freshness,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function forTrain(Train $train, CarbonImmutable $journeyDate): array
    {
        $train->loadMissing('stops.station');
        $now = RailwayClock::now();
        $projection = $this->projector->project($train, $journeyDate, $now);

        $result = $this->providers->liveStatus($train->train_number, $journeyDate);
        if ($result !== null) {
            $live = $this->recorder->record($train, $result['status'], $result['model'], $result['adapter']);

            return $this->fromStored($train, $journeyDate, $live->fresh(self::RELATIONS), $projection, $now);
        }

        $journeyId = TrainJourney::query()
            ->where('train_id', $train->id)
            ->whereDate('journey_date', $journeyDate->format('Y-m-d'))
            ->value('id');
        $stored = $journeyId
            ? TrainLiveStatus::query()->where('journey_id', $journeyId)->with(self::RELATIONS)->first()
            : null;

        if ($stored !== null) {
            return $this->fromStored($train, $journeyDate, $stored, $projection, $now);
        }

        return $this->fromProjection($train, $journeyDate, $projection);
    }

    /**
     * @return array<string, mixed>
     */
    private function fromStored(Train $train, CarbonImmutable $journeyDate, TrainLiveStatus $live, ProjectedPosition $projection, CarbonImmutable $now): array
    {
        $isDemo = $live->provider && $this->providers->adapter($live->provider->key)?->isDemo();
        $type = $live->location_type;
        $nextStop = $this->stopFor($train, $live->next_station_id) ?? $projection->nextStop;
        $scheduledNext = $nextStop ? $this->scheduledArrival($train, $journeyDate, $nextStop) : null;

        $notes = [];
        if ($isDemo) {
            $notes[] = 'DEMO DATA for development. This is a timetable projection, not a real train position.';
        }
        if ($type === LocationType::Estimated) {
            $notes[] = 'Position estimated by shifting the timetable by the provider-reported delay. It is not a GPS position.';
        }
        if ($type === LocationType::Scheduled) {
            $notes[] = 'Position derived from the timetable assuming on-time running.';
        }

        return [
            'train_number' => $train->train_number,
            'journey_date' => $journeyDate->format('Y-m-d'),
            'running_status' => $live->journey?->running_status?->value ?? RunningStatus::Unknown->value,
            'location' => $this->location($type, $live->latitude, $live->longitude),
            'delay_minutes' => $live->delay_minutes,
            'speed_kmh' => $live->speed_kmh,
            'status_text' => $live->status_text,
            'last_station' => $this->station($live->lastStation),
            'next_station' => $nextStop ? [
                ...$this->station($nextStop->station),
                'scheduled_arrival' => RailwayClock::local($scheduledNext),
                'expected_arrival' => $scheduledNext && $live->delay_minutes !== null && ! $isDemo
                    ? RailwayClock::local($scheduledNext->addMinutes($live->delay_minutes))
                    : null,
            ] : null,
            'progress_percent' => $projection->progressPercent,
            'provider' => $live->provider ? [
                'key' => $live->provider->key,
                'name' => $live->provider->name,
                'is_demo' => (bool) $isDemo,
            ] : null,
            'last_reported_at' => $live->last_reported_at?->toIso8601String(),
            'freshness' => $this->freshness->evaluate($live->last_reported_at, $type, $now),
            'running_days_verified' => false,
            'notes' => $notes,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fromProjection(Train $train, CarbonImmutable $journeyDate, ProjectedPosition $projection): array
    {
        $type = $projection->hasPosition() ? LocationType::Scheduled : LocationType::Unknown;
        $notes = [
            'No live provider data is available for this journey.',
            'Running days are not available in the open dataset, so this train may not run on this date.',
        ];
        if ($type === LocationType::Scheduled) {
            $notes[] = 'Position derived from the timetable assuming on-time running. It is not a live position.';
        }

        return [
            'train_number' => $train->train_number,
            'journey_date' => $journeyDate->format('Y-m-d'),
            'running_status' => $projection->status->value,
            'location' => $this->location($type, $projection->latitude, $projection->longitude),
            'delay_minutes' => null,
            'speed_kmh' => null,
            'status_text' => null,
            'last_station' => $this->station($projection->lastStop?->station),
            'next_station' => $projection->nextStop ? [
                ...$this->station($projection->nextStop->station),
                'scheduled_arrival' => RailwayClock::local($projection->nextStopScheduledArrival),
                'expected_arrival' => null,
            ] : null,
            'progress_percent' => $projection->progressPercent,
            'provider' => null,
            'last_reported_at' => null,
            'freshness' => $this->freshness->evaluate(null, $type),
            'running_days_verified' => false,
            'notes' => $notes,
        ];
    }

    /**
     * @return array{type: string, label: string, latitude: ?float, longitude: ?float}
     */
    private function location(LocationType $type, ?float $lat, ?float $lng): array
    {
        return [
            'type' => $type->value,
            'label' => $type->label(),
            'latitude' => $lat,
            'longitude' => $lng,
        ];
    }

    /**
     * @return array{code: string, name: string}|null
     */
    private function station(?Station $station): ?array
    {
        return $station ? ['code' => $station->code, 'name' => $station->name] : null;
    }

    private function stopFor(Train $train, ?int $stationId): ?TrainRoute
    {
        return $stationId ? $train->stops->firstWhere('station_id', $stationId) : null;
    }

    private function scheduledArrival(Train $train, CarbonImmutable $journeyDate, TrainRoute $stop): ?CarbonImmutable
    {
        foreach ($this->projector->timeline($train->stops, $journeyDate) as $entry) {
            if ($entry['stop']->is($stop)) {
                return $entry['arrival'] ?? $entry['departure'];
            }
        }

        return null;
    }
}
