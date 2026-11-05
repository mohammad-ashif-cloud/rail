<?php

namespace App\Domain\Tracking\Services;

use App\Domain\Railway\Enums\RunningStatus;
use App\Domain\Railway\Support\RailwayClock;
use App\Domain\Routes\Models\TrainRoute;
use App\Domain\Tracking\Models\TrainStationEvent;
use App\Domain\Trains\Models\Train;
use Carbon\CarbonImmutable;

/**
 * Per-stop progress of one journey, with the evidence it rests on.
 *
 * Basis, strongest first:
 *  - reported:  the provider observed the train at (or departing) a station of the route, or reported the
 *               journey completed. Earlier stops are passed by route sequence. Only this basis may be shown
 *               as confirmed station passage.
 *  - estimated: the timetable shifted by a provider-reported delay.
 *  - timetable: the timetable assuming on-time running ("timetable progress", never actual passage).
 *  - none:      no running data for this date (future dates; past dates without archived observations).
 *
 * A scheduled time earlier than the clock never marks a stop as passed on its own.
 */
class JourneyTimeline
{
    public const REPORTED = 'reported';

    public const ESTIMATED = 'estimated';

    public const TIMETABLE = 'timetable';

    public const NONE = 'none';

    public function __construct(private readonly TimetableProjector $projector) {}

    /**
     * @param  ?int  $currentIndex  index into the train's stops of the last station (reported or projected)
     * @param  array<int, TrainStationEvent>  $events  stop index => actual times the provider reported there
     * @return array{timeline_basis: string, stops: list<array<string, mixed>>, progress: array{percent: ?float, basis: ?string}, segment: ?array{from: ?string, to: ?string}}
     */
    public function build(
        Train $train,
        CarbonImmutable $journeyDate,
        string $basis,
        RunningStatus $status,
        ?int $currentIndex,
        bool $atStation,
        ?float $timetablePercent = null,
        array $events = [],
    ): array {
        $timeline = $this->projector->timeline($train->stops, $journeyDate);

        $placed = $currentIndex !== null || in_array($status, [RunningStatus::Completed, RunningStatus::NotStarted], true);
        if ($basis !== self::NONE && ! $placed && $status !== RunningStatus::Cancelled) {
            $basis = self::NONE; // nothing to place the train with
        }

        $stops = [];
        foreach ($timeline as $i => $entry) {
            $stop = $entry['stop'];
            $event = $basis === self::REPORTED ? ($events[$i] ?? null) : null;
            $state = $this->state($basis, $status, $currentIndex, $i);
            $stops[] = [
                'sequence' => $stop->sequence,
                'station_code' => $stop->station?->code,
                'scheduled_arrival' => RailwayClock::local($entry['arrival']),
                'scheduled_departure' => RailwayClock::local($entry['departure']),
                'state' => $state,
                // Only provider observations confirm a passage; timetable and estimated states never do.
                'confirmed' => $basis === self::REPORTED && in_array($state, ['passed', 'current'], true),
                'actual_arrival' => RailwayClock::local($event?->actual_arrival),
                'actual_departure' => RailwayClock::local($event?->actual_departure),
                'arrival_delay_minutes' => $event?->arrival_delay_minutes,
                'departure_delay_minutes' => $event?->departure_delay_minutes,
            ];
        }

        $segment = null;
        if ($basis !== self::NONE && $currentIndex !== null && ! $atStation && $status === RunningStatus::Running && isset($timeline[$currentIndex + 1])) {
            $segment = [
                'from' => $timeline[$currentIndex]['stop']->station?->code,
                'to' => $timeline[$currentIndex + 1]['stop']->station?->code,
            ];
        }

        return [
            'timeline_basis' => $basis,
            'stops' => $stops,
            'progress' => $this->progress($train, $basis, $status, $currentIndex, $timetablePercent),
            'segment' => $segment,
        ];
    }

    /** Index of the first stop calling at $stationId, or null when the station is not on this route. */
    public function indexOfStation(Train $train, ?int $stationId): ?int
    {
        if ($stationId === null) {
            return null;
        }
        $index = $train->stops->values()->search(fn (TrainRoute $s) => $s->station_id === $stationId);

        return $index === false ? null : $index;
    }

    public function indexOfStop(Train $train, ?TrainRoute $stop): ?int
    {
        if ($stop === null) {
            return null;
        }
        $index = $train->stops->values()->search(fn (TrainRoute $s) => $s->is($stop));

        return $index === false ? null : $index;
    }

    private function state(string $basis, RunningStatus $status, ?int $currentIndex, int $i): string
    {
        return match (true) {
            $basis === self::NONE, $status === RunningStatus::Cancelled => 'scheduled',
            $status === RunningStatus::Completed => 'passed',
            $status === RunningStatus::NotStarted => 'upcoming',
            $currentIndex === null => 'scheduled',
            $i < $currentIndex => 'passed',
            $i === $currentIndex => 'current',
            default => 'upcoming',
        };
    }

    /**
     * Reported: the dataset's route distance to the reported station over the route length.
     * Estimated/timetable: elapsed scheduled time. None: no percentage at all.
     *
     * @return array{percent: ?float, basis: ?string}
     */
    private function progress(Train $train, string $basis, RunningStatus $status, ?int $currentIndex, ?float $timetablePercent): array
    {
        if ($basis === self::REPORTED) {
            if ($status === RunningStatus::Completed) {
                return ['percent' => 100.0, 'basis' => 'route_distance'];
            }
            $stops = $train->stops->values();
            $at = $currentIndex !== null ? $stops[$currentIndex]?->distance_km : null;
            $total = $stops->last()?->distance_km;
            if ($at !== null && $total !== null && $total > 0) {
                return ['percent' => round(max(0, min(100, $at / $total * 100)), 1), 'basis' => 'route_distance'];
            }

            return ['percent' => null, 'basis' => null];
        }

        if (in_array($basis, [self::ESTIMATED, self::TIMETABLE], true) && $timetablePercent !== null) {
            return ['percent' => $timetablePercent, 'basis' => $basis];
        }

        return ['percent' => null, 'basis' => null];
    }
}
