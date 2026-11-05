<?php

namespace App\Domain\Tracking\Services;

use App\Domain\Crowd\Services\CrowdPositionService;
use App\Domain\Providers\Services\ProviderManager;
use App\Domain\Railway\Enums\JourneyPhase;
use App\Domain\Railway\Enums\LocationType;
use App\Domain\Railway\Enums\RunningStatus;
use App\Domain\Railway\Support\RailwayClock;
use App\Domain\Routes\Models\TrainRoute;
use App\Domain\Stations\Models\Station;
use App\Domain\Tracking\Data\ProjectedPosition;
use App\Domain\Tracking\Models\TrainJourney;
use App\Domain\Tracking\Models\TrainLiveStatus;
use App\Domain\Tracking\Models\TrainStationEvent;
use App\Domain\Trains\Models\Train;
use App\Domain\Trains\Services\TrainInsightsService;
use Carbon\CarbonImmutable;

/**
 * Builds the tracking view for one train journey (train + journey date).
 *
 *  - Current journeys prefer provider data, then stored observations, then a clearly-labelled
 *    timetable projection.
 *  - Past journeys use archived observations for that date only; without them only the timetable is shown.
 *  - Future journeys show the timetable only: no position, delay or progress.
 *
 * Everything is scoped to the requested journey date; nothing from another date is used.
 */
class LiveStatusService
{
    private const RELATIONS = ['provider', 'lastStation', 'nextStation', 'journey'];

    /** An expected arrival this far before the latest report contradicts it (the train is not there yet). */
    private const EXPECTED_ARRIVAL_TOLERANCE_MINUTES = 30;

    /** An earlier journey stays current this long past its scheduled arrival: it may be running late. */
    private const LATE_RUNNING_GRACE_HOURS = 12;

    private const RUNNING_DAYS_NOTE = 'Running days are not available in the open dataset, so this train may not run on this date.';

    public function __construct(
        private readonly ProviderManager $providers,
        private readonly JourneyRecorder $recorder,
        private readonly TimetableProjector $projector,
        private readonly FreshnessEvaluator $freshness,
        private readonly JourneyTimeline $timeline,
        private readonly TrainInsightsService $insights,
        private readonly CrowdPositionService $crowd,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function forTrain(Train $train, CarbonImmutable $journeyDate, ?CarbonImmutable $now = null): array
    {
        $train->loadMissing('stops.station');
        $this->timetableSource = $train->getAttribute('timetable_source') ?? 'dataset';
        $now ??= RailwayClock::now();
        $projection = $this->projector->project($train, $journeyDate, $now);
        $phase = $this->phase($journeyDate, $projection, $now);
        // RailRadar's current timetable, when available: does the train start its journey on this weekday?
        $runsOn = $this->insights->runsOn($train->train_number, $journeyDate);

        $status = $this->withRunningDays($this->resolve($train, $journeyDate, $phase, $projection, $now, $runsOn), $train, $journeyDate, $runsOn);

        return $phase === JourneyPhase::Current ? $this->withPassengerPosition($status, $train, $journeyDate, $now) : $status;
    }

    /**
     * Passengers' shared GPS (opt-in, see docs/crowd-positions.md) replaces the location when it is newer than the
     * provider's. It is a real observation, so `reported`, but always marked `basis: passengers` with the number of
     * phones; delay, stations and the timeline stay as reported by the provider (nothing is derived from it).
     *
     * @param  array<string, mixed>  $status
     * @return array<string, mixed>
     */
    private function withPassengerPosition(array $status, Train $train, CarbonImmutable $journeyDate, CarbonImmutable $now): array
    {
        $journeyId = TrainJourney::query()->where('train_id', $train->id)->whereDate('journey_date', $journeyDate->format('Y-m-d'))->value('id');
        $crowd = $journeyId ? ($this->crowd->forJourneys([(int) $journeyId], $now)[(int) $journeyId] ?? null) : null;
        $providerAt = $status['last_reported_at'] ? CarbonImmutable::parse($status['last_reported_at']) : null;
        $providerReported = $status['location']['type'] === LocationType::Reported->value;
        if ($crowd === null || ($providerReported && $providerAt !== null && $providerAt->gte($crowd['reported_at']))) {
            return $status;
        }

        $phones = $crowd['contributors'];
        $status['location'] = [
            'type' => LocationType::Reported->value,
            'label' => $phones === 1 ? "Reported by 1 passenger's phone" : "Reported by {$phones} passengers' phones",
            'latitude' => $crowd['latitude'],
            'longitude' => $crowd['longitude'],
            'basis' => 'passengers',
            'contributors' => $phones,
            'reported_at' => $crowd['reported_at']->toIso8601String(),
        ];
        $status['speed_kmh'] ??= $crowd['speed_kmh'];
        $status['notes'][] = ($phones === 1 ? 'Position from the GPS of a passenger' : "Position from the GPS of {$phones} passengers")
            .' on this train who chose to share it. It is checked against the route and timetable, but it is not an official report.';

        return $status;
    }

    /**
     * @return array<string, mixed>
     */
    private function resolve(Train $train, CarbonImmutable $journeyDate, JourneyPhase $phase, ProjectedPosition $projection, CarbonImmutable $now, ?bool $runsOn): array
    {
        if ($phase === JourneyPhase::Future) {
            return $this->timetableOnly($train, $journeyDate, $phase, $runsOn);
        }

        // Provider observations always win: a "not running" timetable entry is no reason to hide a reported run.
        if ($phase === JourneyPhase::Current) {
            $result = $this->providers->liveStatus($train->train_number, $journeyDate);
            if ($result !== null) {
                $live = $this->recorder->record($train, $result['status'], $result['model'], $result['adapter']);

                return $this->fromStored($train, $journeyDate, $phase, $live->fresh(self::RELATIONS), $projection, $now);
            }
        }

        $stored = $this->stored($train, $journeyDate);
        // Stored demo data (from demo:refresh, for the radar) is not shown when a real provider is configured.
        if ($stored !== null && $stored->provider && $this->providers->adapter($stored->provider->key)?->isDemo() && $this->providers->hasLiveProvider()) {
            $stored = null;
        }
        if ($stored !== null) {
            return $this->fromStored($train, $journeyDate, $phase, $stored, $projection, $now);
        }

        // No timetable projection for a date the current timetable says the train does not run.
        return $phase === JourneyPhase::Current && $runsOn !== false
            ? $this->fromProjection($train, $journeyDate, $phase, $projection)
            : $this->timetableOnly($train, $journeyDate, $phase, $runsOn);
    }

    /**
     * Running-day fields, and the note about them, from RailRadar's current timetable when it is known.
     *
     * @param  array<string, mixed>  $status
     * @return array<string, mixed>
     */
    private function withRunningDays(array $status, Train $train, CarbonImmutable $journeyDate, ?bool $runsOn): array
    {
        $status['running_days_verified'] = $runsOn !== null;
        $status['runs_on_date'] = $runsOn;
        $status['running_days'] = $runsOn !== null ? $this->insights->runningDays($train->train_number) : null;
        $status['running_days_source'] = $runsOn !== null ? 'current timetable' : null;

        if ($runsOn !== null) {
            $weekday = $journeyDate->setTimezone(RailwayClock::timezone())->format('l');
            $note = $runsOn
                ? "The current timetable lists this train as starting its journey on {$weekday}s."
                : "The current timetable does not list this train as starting its journey on {$weekday}s, so it is not expected to run on this date.";
            $status['notes'] = array_values(array_filter($status['notes'], fn ($n) => $n !== self::RUNNING_DAYS_NOTE));
            $status['notes'][] = $note;
        }

        return $status;
    }

    public function phase(CarbonImmutable $journeyDate, ProjectedPosition $projection, CarbonImmutable $now): JourneyPhase
    {
        $date = $journeyDate->setTimezone(RailwayClock::timezone())->format('Y-m-d');
        $today = $now->setTimezone(RailwayClock::timezone())->format('Y-m-d');

        if ($date > $today) {
            return JourneyPhase::Future;
        }
        if ($date === $today) {
            return JourneyPhase::Current;
        }

        // Started on an earlier day: still current while the (multi-day or late) journey may be under way.
        $end = $projection->scheduledArrival;

        return $end !== null && $now->lessThan($end->addHours(self::LATE_RUNNING_GRACE_HOURS))
            ? JourneyPhase::Current
            : JourneyPhase::Past;
    }

    private function stored(Train $train, CarbonImmutable $journeyDate): ?TrainLiveStatus
    {
        $journeyId = TrainJourney::query()
            ->where('train_id', $train->id)
            ->whereDate('journey_date', $journeyDate->format('Y-m-d'))
            ->value('id');

        return $journeyId
            ? TrainLiveStatus::query()->where('journey_id', $journeyId)->with(self::RELATIONS)->first()
            : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function fromStored(Train $train, CarbonImmutable $journeyDate, JourneyPhase $phase, TrainLiveStatus $live, ProjectedPosition $projection, CarbonImmutable $now): array
    {
        $adapter = $live->provider ? $this->providers->adapter($live->provider->key) : null;
        $isDemo = (bool) $adapter?->isDemo();
        $type = $live->location_type;
        $status = $live->journey?->running_status ?? RunningStatus::Unknown;
        $current = $phase === JourneyPhase::Current;
        $notes = [];

        // Prefer the provider's current timetable: the open dataset's timings are from about 2016.
        if ($live->nextStation !== null && $live->next_scheduled_arrival !== null) {
            $nextStation = $live->nextStation;
            $scheduledNext = $live->next_scheduled_arrival;
            $scheduleSource = 'provider';
        } else {
            $nextStop = $this->stopFor($train, $live->next_station_id) ?? ($current ? $projection->nextStop : null);
            $nextStation = $nextStop?->station;
            $scheduledNext = $nextStop ? $this->scheduledArrival($train, $journeyDate, $nextStop) : null;
            $scheduleSource = $this->scheduleSource($train);
        }

        $expectedNext = $scheduledNext && $live->delay_minutes !== null && ! $isDemo
            ? $scheduledNext->addMinutes($live->delay_minutes)
            : null;
        if ($expectedNext && $scheduleSource === 'open_dataset' && $live->last_reported_at
            && $expectedNext->lt($live->last_reported_at->subMinutes(self::EXPECTED_ARRIVAL_TOLERANCE_MINUTES))) {
            // The train has not reached the station yet, so the old timetable must be out of date.
            $expectedNext = null;
            $notes[] = 'The expected arrival is not shown because the open-dataset timetable for this train appears out of date.';
        }

        if ($phase === JourneyPhase::Past) {
            $notes[] = 'Historical journey: archived observations recorded for this date. Nothing here is live.';
        }
        if ($isDemo) {
            $notes[] = 'DEMO DATA for development. This is a timetable projection, not a real train position.';
        }
        if ($type === LocationType::Estimated) {
            $notes[] = 'Position estimated from the station or delay reported by the provider. It is not a GPS position.';
        }
        if ($type === LocationType::Scheduled) {
            $notes[] = 'Position derived from the timetable assuming on-time running.';
        }
        if ($note = $adapter?->sourceNote()) {
            $notes[] = $note;
        }

        $journey = $this->storedTimeline($train, $journeyDate, $live, $status, $isDemo, $current, $projection, $now);

        return [
            'train_number' => $train->train_number,
            'journey_date' => $journeyDate->format('Y-m-d'),
            ...$this->phaseFields($phase),
            'running_status' => $status->value,
            'location' => $this->location($type, $live->latitude, $live->longitude),
            'delay_minutes' => $live->delay_minutes,
            'speed_kmh' => $live->speed_kmh,
            'status_text' => $live->status_text,
            'last_station' => $this->station($live->lastStation),
            'last_station_reported' => $live->last_station_reported && $live->lastStation !== null,
            'next_station' => $nextStation ? [
                ...$this->station($nextStation),
                'scheduled_arrival' => RailwayClock::local($scheduledNext),
                'expected_arrival' => RailwayClock::local($expectedNext),
                'schedule_source' => $scheduledNext ? $scheduleSource : null,
            ] : null,
            'progress_percent' => $journey['progress']['percent'],
            ...$journey,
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
     * Station states for a stored observation. Only a station the provider itself reported (or a
     * reported completion) counts as confirmed; everything weaker is only used for current journeys.
     *
     * @return array<string, mixed>
     */
    private function storedTimeline(Train $train, CarbonImmutable $journeyDate, TrainLiveStatus $live, RunningStatus $status, bool $isDemo, bool $current, ProjectedPosition $projection, CarbonImmutable $now): array
    {
        $events = $isDemo ? [] : $this->stationEvents($train, $live->journey_id);
        $reportedIndex = $live->last_station_reported ? $this->timeline->indexOfStation($train, $live->last_station_id) : null;
        // A station with an actual time has been reached, even when the latest report names no station.
        if ($events !== []) {
            $reportedIndex = max($reportedIndex ?? 0, max(array_keys($events)));
        }

        if (! $isDemo && ($reportedIndex !== null || $status === RunningStatus::Completed || $status === RunningStatus::Cancelled)) {
            return $this->timeline->build(
                $train, $journeyDate, JourneyTimeline::REPORTED, $status, $reportedIndex, $status === RunningStatus::AtStation, null, $events,
            );
        }

        if ($current && ! $isDemo && $live->delay_minutes !== null) {
            $shifted = $this->projector->project($train, $journeyDate, $now->subMinutes($live->delay_minutes));

            return $this->timeline->build(
                $train, $journeyDate, JourneyTimeline::ESTIMATED, $shifted->status,
                $this->timeline->indexOfStop($train, $shifted->lastStop), $shifted->status === RunningStatus::AtStation,
                $shifted->progressPercent,
            );
        }

        if ($current) {
            return $this->projectedTimeline($train, $journeyDate, $projection);
        }

        return $this->timeline->build($train, $journeyDate, JourneyTimeline::NONE, $status, null, false);
    }

    /**
     * @return array<string, mixed>
     */
    private function projectedTimeline(Train $train, CarbonImmutable $journeyDate, ProjectedPosition $projection): array
    {
        return $this->timeline->build(
            $train, $journeyDate, JourneyTimeline::TIMETABLE, $projection->status,
            $this->timeline->indexOfStop($train, $projection->lastStop), $projection->status === RunningStatus::AtStation,
            $projection->progressPercent,
        );
    }

    /**
     * This journey's reported station events, keyed by the index of the matching stop on our route.
     * Matched by station code in route order; events at stations not on our (2016) route are left out.
     *
     * @return array<int, TrainStationEvent>
     */
    private function stationEvents(Train $train, ?int $journeyId): array
    {
        if ($journeyId === null) {
            return [];
        }

        $events = TrainStationEvent::query()->where('journey_id', $journeyId)->orderBy('sequence')->get();
        $stops = $train->stops->values();
        $matched = [];
        $from = 0;
        foreach ($events as $event) {
            for ($i = $from; $i < $stops->count(); $i++) {
                if ($stops[$i]->station?->code === $event->station_code) {
                    $matched[$i] = $event;
                    $from = $i + 1;
                    break;
                }
            }
        }

        return $matched;
    }

    /**
     * Current journey without any provider data: the timetable projection, clearly labelled.
     *
     * @return array<string, mixed>
     */
    private function fromProjection(Train $train, CarbonImmutable $journeyDate, JourneyPhase $phase, ProjectedPosition $projection): array
    {
        $type = $projection->hasPosition() ? LocationType::Scheduled : LocationType::Unknown;
        $notes = ['No live provider data is available for this journey.', self::RUNNING_DAYS_NOTE];
        if ($type === LocationType::Scheduled) {
            $notes[] = 'Position derived from the timetable assuming on-time running. It is not a live position.';
        }
        $journey = $this->projectedTimeline($train, $journeyDate, $projection);

        return [
            'train_number' => $train->train_number,
            'journey_date' => $journeyDate->format('Y-m-d'),
            ...$this->phaseFields($phase),
            'running_status' => $projection->status->value,
            'location' => $this->location($type, $projection->latitude, $projection->longitude),
            'delay_minutes' => null,
            'speed_kmh' => null,
            'status_text' => null,
            'last_station' => $this->station($projection->lastStop?->station),
            'last_station_reported' => false,
            'next_station' => $projection->nextStop ? [
                ...$this->station($projection->nextStop->station),
                'scheduled_arrival' => RailwayClock::local($projection->nextStopScheduledArrival),
                'expected_arrival' => null,
                'schedule_source' => $projection->nextStopScheduledArrival ? $this->scheduleSource($train) : null,
            ] : null,
            'progress_percent' => $journey['progress']['percent'],
            ...$journey,
            'provider' => null,
            'last_reported_at' => null,
            'freshness' => $this->freshness->evaluate(null, $type),
            'running_days_verified' => false,
            'notes' => $notes,
        ];
    }

    /**
     * Future journeys, and past journeys without archived observations: the timetable and nothing else.
     *
     * @return array<string, mixed>
     */
    private function timetableOnly(Train $train, CarbonImmutable $journeyDate, JourneyPhase $phase, ?bool $runsOn = null): array
    {
        $notes = $runsOn === false
            ? ['Not scheduled to run on this date per the current timetable. No position, delay or progress is shown.']
            : ($phase === JourneyPhase::Future
            ? ['Scheduled journey: the timetable for this date. No position, delay or progress is shown before the journey runs.']
            : ['No archived running data is available for this date. The timetable is shown, not what actually happened.']);
        $notes[] = self::RUNNING_DAYS_NOTE;
        $journey = $this->timeline->build($train, $journeyDate, JourneyTimeline::NONE, RunningStatus::Unknown, null, false);

        return [
            'train_number' => $train->train_number,
            'journey_date' => $journeyDate->format('Y-m-d'),
            ...$this->phaseFields($phase),
            ...($runsOn === false ? ['phase_label' => 'Not scheduled on this date'] : []),
            'running_status' => RunningStatus::Unknown->value,
            'location' => $this->location(LocationType::Unknown, null, null),
            'delay_minutes' => null,
            'speed_kmh' => null,
            'status_text' => null,
            'last_station' => null,
            'last_station_reported' => false,
            'next_station' => null,
            'progress_percent' => null,
            ...$journey,
            'provider' => null,
            'last_reported_at' => null,
            'freshness' => $this->freshness->evaluate(null, LocationType::Unknown),
            'running_days_verified' => false,
            'notes' => $notes,
        ];
    }

    /**
     * @return array{phase: string, phase_label: string, timetable_source: string}
     */
    private function phaseFields(JourneyPhase $phase): array
    {
        return ['phase' => $phase->value, 'phase_label' => $phase->label(), 'timetable_source' => $this->timetableSource];
    }

    /** provider = RailRadar's current timetable (see CurrentTimetableService); open_dataset = about 2016. */
    private function scheduleSource(Train $train): string
    {
        return $train->getAttribute('timetable_source') === 'railradar' ? 'provider' : 'open_dataset';
    }

    private string $timetableSource = 'dataset';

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
