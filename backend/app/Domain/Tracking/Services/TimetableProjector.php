<?php

namespace App\Domain\Tracking\Services;

use App\Domain\Railway\Enums\RunningStatus;
use App\Domain\Railway\Support\RailwayClock;
use App\Domain\Routes\Models\TrainRoute;
use App\Domain\Tracking\Data\ProjectedPosition;
use App\Domain\Trains\Models\Train;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Projects a train's timetable onto the clock.
 *
 * Method (documented in docs/railway-data-providers.md):
 *  1. Each stop's timetable time + day offset is resolved to an absolute instant for the journey date
 *     (Asia/Kolkata), forcing times to be monotonic (handles midnight crossings).
 *  2. At instant T the train is "at station" during a halt, or between two consecutive stops; the
 *     position between stops is linearly interpolated by elapsed time.
 *  3. The result is a timetable projection (LocationType::Scheduled). Shifting T by a provider-reported
 *     delay produces an estimate (LocationType::Estimated). Neither is ever a reported position.
 */
class TimetableProjector
{
    /**
     * @param  Collection<int, TrainRoute>  $stops  ordered by sequence, with `station` loaded
     * @return list<array{stop: TrainRoute, arrival: ?CarbonImmutable, departure: ?CarbonImmutable}>
     */
    public function timeline(Collection $stops, CarbonImmutable $journeyDate): array
    {
        $timeline = [];
        $previous = null;

        foreach ($stops->values() as $stop) {
            $day = max(1, (int) $stop->day_offset);
            $arrival = $stop->arrival_time ? RailwayClock::at($journeyDate, $day, $stop->arrival_time) : null;
            $departure = $stop->departure_time ? RailwayClock::at($journeyDate, $day, $stop->departure_time) : null;

            $arrival = $this->notBefore($arrival, $previous);
            $departure = $this->notBefore($departure, $arrival ?? $previous);

            $timeline[] = ['stop' => $stop, 'arrival' => $arrival, 'departure' => $departure];
            $previous = $departure ?? $arrival ?? $previous;
        }

        return $timeline;
    }

    public function project(Train $train, CarbonImmutable $journeyDate, CarbonImmutable $at): ProjectedPosition
    {
        $stops = $train->relationLoaded('stops') ? $train->stops : $train->stops()->with('station')->get();
        $timeline = $this->timeline($stops, $journeyDate);

        if (count($timeline) < 2) {
            return new ProjectedPosition(RunningStatus::Unknown, null, null, null, null, null, null, null, null);
        }

        $first = $timeline[0];
        $last = $timeline[count($timeline) - 1];
        $start = $first['departure'] ?? $first['arrival'];
        $end = $last['arrival'] ?? $last['departure'];

        if ($start === null || $end === null || $end->lessThanOrEqualTo($start)) {
            return new ProjectedPosition(RunningStatus::Unknown, null, null, null, null, null, null, $start, $end);
        }

        $progress = fn (CarbonImmutable $t) => round(
            max(0, min(100, ($t->getTimestamp() - $start->getTimestamp()) / ($end->getTimestamp() - $start->getTimestamp()) * 100)),
            1
        );

        if ($at->lessThan($start)) {
            return new ProjectedPosition(
                RunningStatus::NotStarted, null, null, null, $first['stop'], $start, 0.0, $start, $end
            );
        }

        if ($at->greaterThanOrEqualTo($end)) {
            return new ProjectedPosition(
                RunningStatus::Completed, null, null, $last['stop'], null, null, 100.0, $start, $end
            );
        }

        for ($i = 0; $i < count($timeline) - 1; $i++) {
            $current = $timeline[$i];
            $next = $timeline[$i + 1];
            $arrived = $current['arrival'] ?? $current['departure'];
            $departed = $current['departure'] ?? $current['arrival'];
            $nextArrival = $next['arrival'] ?? $next['departure'];

            if ($arrived && $departed && $at->greaterThanOrEqualTo($arrived) && $at->lessThan($departed)) {
                $station = $current['stop']->station;

                return new ProjectedPosition(
                    RunningStatus::AtStation,
                    $station?->latitude,
                    $station?->longitude,
                    $current['stop'],
                    $next['stop'],
                    $nextArrival,
                    $progress($at),
                    $start,
                    $end,
                );
            }

            if ($departed && $nextArrival && $at->greaterThanOrEqualTo($departed) && $at->lessThan($nextArrival)) {
                [$lat, $lng] = $this->interpolate($current['stop'], $next['stop'], $departed, $nextArrival, $at);

                return new ProjectedPosition(
                    RunningStatus::Running, $lat, $lng, $current['stop'], $next['stop'], $nextArrival, $progress($at), $start, $end
                );
            }
        }

        return new ProjectedPosition(RunningStatus::Unknown, null, null, null, null, null, $progress($at), $start, $end);
    }

    /**
     * @return array{0: ?float, 1: ?float}
     */
    private function interpolate(TrainRoute $from, TrainRoute $to, CarbonImmutable $departed, CarbonImmutable $arrives, CarbonImmutable $at): array
    {
        $a = $from->station;
        $b = $to->station;

        if (! $a?->hasCoordinates() || ! $b?->hasCoordinates()) {
            return [null, null];
        }

        $span = max(1, $arrives->getTimestamp() - $departed->getTimestamp());
        $f = ($at->getTimestamp() - $departed->getTimestamp()) / $span;

        return [
            round($a->latitude + ($b->latitude - $a->latitude) * $f, 6),
            round($a->longitude + ($b->longitude - $a->longitude) * $f, 6),
        ];
    }

    private function notBefore(?CarbonImmutable $time, ?CarbonImmutable $floor): ?CarbonImmutable
    {
        if ($time === null || $floor === null) {
            return $time;
        }
        // Dataset day offsets occasionally lag a midnight crossing; roll forward at most three days.
        for ($i = 0; $i < 3 && $time->lessThan($floor); $i++) {
            $time = $time->addDay();
        }

        return $time;
    }
}
