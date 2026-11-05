<?php

namespace App\Domain\Tracking\Services;

use App\Domain\Alerts\Jobs\EvaluateTrainAlerts;
use App\Domain\Providers\Contracts\RailwayDataProvider;
use App\Domain\Providers\Data\ProviderLiveStatus;
use App\Domain\Providers\Models\RailwayProvider;
use App\Domain\Railway\Enums\LocationType;
use App\Domain\Railway\Enums\RunningStatus;
use App\Domain\Railway\Support\RailwayClock;
use App\Domain\Stations\Models\Station;
use App\Domain\Tracking\Data\ProjectedPosition;
use App\Domain\Tracking\Models\TrainJourney;
use App\Domain\Tracking\Models\TrainLiveStatus;
use App\Domain\Tracking\Models\TrainStationEvent;
use App\Domain\Tracking\Models\TrainStatusHistory;
use App\Domain\Trains\Models\Train;
use Illuminate\Support\Facades\DB;

/**
 * Persists a provider observation as the journey's latest status and appends history.
 *
 * Classification rules:
 *  - provider supplied coordinates  -> the provider's declared basis (reported / scheduled for demo)
 *  - provider reported a station    -> that station, or interpolated along the route by distance = estimated
 *  - provider supplied delay only   -> timetable projection shifted by the delay = estimated
 *  - neither                        -> unknown (no position)
 */
class JourneyRecorder
{
    /** Straight lines between stations further apart than this stray too far from the track. */
    private const MAX_INTERPOLATION_KM = 60;

    public function __construct(private readonly TimetableProjector $projector) {}

    public function record(Train $train, ProviderLiveStatus $status, RailwayProvider $model, RailwayDataProvider $adapter): TrainLiveStatus
    {
        $journeyDate = RailwayClock::journeyDate($status->journeyDate);

        [$lat, $lng, $type, $projection] = $this->resolvePosition($train, $status, $journeyDate);

        $codes = array_filter([
            $status->lastStationCode ?? $projection?->lastStop?->station?->code,
            $status->nextStationCode ?? $projection?->nextStop?->station?->code,
        ]);
        $stations = $codes ? Station::query()->whereIn('code', $codes)->pluck('id', 'code') : collect();
        $lastCode = $status->lastStationCode ?? $projection?->lastStop?->station?->code;
        $nextCode = $status->nextStationCode ?? $projection?->nextStop?->station?->code;
        // A station the provider observed, as opposed to one filled in from the timetable projection.
        $stationReported = $status->lastStationCode !== null
            && $status->locationType === LocationType::Reported
            && ! $adapter->isDemo();

        $events = $adapter->isDemo() ? [] : $status->stationEvents;

        $live = DB::transaction(function () use ($train, $status, $model, $lat, $lng, $type, $stations, $lastCode, $nextCode, $stationReported, $events, $adapter) {
            $journey = TrainJourney::query()->firstOrCreate(
                ['train_id' => $train->id, 'journey_date' => $status->journeyDate],
                ['running_status' => RunningStatus::Unknown],
            );

            $previous = TrainLiveStatus::query()->where('journey_id', $journey->id)->first();
            // Demo data never replaces another provider's observation of the same journey.
            if ($adapter->isDemo() && $previous !== null && $previous->provider_id !== null && $previous->provider_id !== $model->id) {
                return $previous;
            }

            $journey->running_status = $status->runningStatus;
            if ($status->runningStatus === RunningStatus::Running && $journey->started_at === null) {
                $journey->started_at = $status->reportedAt;
            }
            if ($status->runningStatus === RunningStatus::Completed && $journey->completed_at === null) {
                $journey->completed_at = $status->reportedAt;
            }
            $journey->save();

            $live = TrainLiveStatus::query()->updateOrCreate(
                ['journey_id' => $journey->id],
                [
                    'provider_id' => $model->id,
                    'latitude' => $lat,
                    'longitude' => $lng,
                    'speed_kmh' => $status->speedKmh,
                    'delay_minutes' => $status->delayMinutes,
                    'location_type' => $type,
                    'last_station_id' => $lastCode ? $stations[$lastCode] ?? null : null,
                    'last_station_reported' => $stationReported,
                    'next_station_id' => $nextCode ? $stations[$nextCode] ?? null : null,
                    // Only meaningful together with the provider's own next station.
                    'next_scheduled_arrival' => $status->nextStationCode !== null ? $status->nextScheduledArrival : null,
                    'status_text' => $status->statusText,
                    'last_reported_at' => $status->reportedAt,
                ],
            );

            foreach ($events as $event) {
                $row = TrainStationEvent::query()->firstOrNew(
                    ['journey_id' => $journey->id, 'sequence' => $event['sequence'], 'station_code' => $event['code']],
                );
                // A later report may omit a time an earlier one carried: keep what is known.
                $row->fill(array_filter([
                    'provider_id' => $model->id,
                    'actual_arrival' => $event['actual_arrival'],
                    'actual_departure' => $event['actual_departure'],
                    'arrival_delay_minutes' => $event['arrival_delay'],
                    'departure_delay_minutes' => $event['departure_delay'],
                    'recorded_at' => $status->reportedAt,
                ], fn ($v) => $v !== null))->save();
            }

            if ($this->changed($previous, $live)) {
                TrainStatusHistory::create([
                    'journey_id' => $journey->id,
                    'provider_id' => $model->id,
                    'station_id' => $live->last_station_id,
                    'latitude' => $lat,
                    'longitude' => $lng,
                    'location_type' => $type,
                    'status' => $status->runningStatus->value,
                    'delay_minutes' => $status->delayMinutes,
                    'recorded_at' => $status->reportedAt,
                ]);
            }

            return $live;
        });

        $cancelled = $status->runningStatus === RunningStatus::Cancelled;
        if (! $adapter->isDemo() && ($cancelled || in_array($type, [LocationType::Reported, LocationType::Estimated], true))) {
            EvaluateTrainAlerts::dispatch($live->id)->afterCommit();
        }

        return $live;
    }

    /**
     * @return array{0: ?float, 1: ?float, 2: LocationType, 3: ?ProjectedPosition}
     */
    private function resolvePosition(Train $train, ProviderLiveStatus $status, $journeyDate): array
    {
        $train->loadMissing('stops.station');

        if ($status->hasPosition()) {
            $projection = $status->lastStationCode || $status->nextStationCode
                ? null
                : $this->projector->project($train, $journeyDate, $status->reportedAt);

            return [$status->latitude, $status->longitude, $status->locationType, $projection];
        }

        if ($status->locationType === LocationType::Reported && ($position = $this->stationPosition($status)) !== null) {
            return [$position[0], $position[1], LocationType::Estimated, null];
        }

        if ($status->delayMinutes !== null && $status->locationType === LocationType::Reported) {
            $shifted = $status->reportedAt->subMinutes($status->delayMinutes);
            $projection = $this->projector->project($train, $journeyDate, $shifted);
            if ($projection->hasPosition()) {
                return [$projection->latitude, $projection->longitude, LocationType::Estimated, $projection];
            }

            return [null, null, LocationType::Unknown, $projection];
        }

        return [null, null, LocationType::Unknown, null];
    }

    /**
     * Position from a reported station: the station itself when the train is there, otherwise a point on the
     * straight line between the nearest route points either side of the reported distance that have
     * coordinates in our reference data.
     *
     * @return array{0: float, 1: float}|null
     */
    private function stationPosition(ProviderLiveStatus $status): ?array
    {
        $atStation = in_array($status->runningStatus, [RunningStatus::AtStation, RunningStatus::Completed], true);
        $codes = $atStation ? array_filter([$status->lastStationCode]) : array_column($status->routeKm, 'code');
        if ($codes === [] || (! $atStation && $status->distanceKm === null)) {
            return null;
        }

        $stations = Station::query()->whereIn('code', $codes)
            ->whereNotNull('latitude')->whereNotNull('longitude')
            ->get(['code', 'latitude', 'longitude'])->keyBy('code');

        if ($atStation) {
            $station = $stations[$status->lastStationCode] ?? null;

            return $station ? [(float) $station->latitude, (float) $station->longitude] : null;
        }

        $before = $after = null;
        foreach ($status->routeKm as $point) {
            $station = $stations[$point['code']] ?? null;
            if ($station === null) {
                continue;
            }
            if ($point['km'] <= $status->distanceKm) {
                $before = [$station, $point['km']];
            } elseif ($after === null) {
                $after = [$station, $point['km']];
            }
        }
        if ($before === null || $after === null || $after[1] - $before[1] > self::MAX_INTERPOLATION_KM) {
            return null;
        }

        [$from, $fromKm] = $before;
        [$to, $toKm] = $after;
        $p = ($status->distanceKm - $fromKm) / ($toKm - $fromKm);

        return [
            round((float) $from->latitude + ((float) $to->latitude - (float) $from->latitude) * $p, 6),
            round((float) $from->longitude + ((float) $to->longitude - (float) $from->longitude) * $p, 6),
        ];
    }

    private function changed(?TrainLiveStatus $previous, TrainLiveStatus $current): bool
    {
        if ($previous === null) {
            return true;
        }

        return $previous->latitude !== $current->latitude
            || $previous->longitude !== $current->longitude
            || $previous->delay_minutes !== $current->delay_minutes
            || $previous->last_station_id !== $current->last_station_id
            || $previous->last_reported_at?->diffInMinutes($current->last_reported_at, true) >= 5;
    }
}
