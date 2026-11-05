<?php

namespace App\Domain\Crowd\Services;

use App\Domain\Crowd\Models\CrowdSample;
use App\Domain\Railway\Enums\JourneyPhase;
use App\Domain\Railway\Enums\RunningStatus;
use App\Domain\Railway\Support\RailwayClock;
use App\Domain\Tracking\Models\TrainJourney;
use App\Domain\Tracking\Services\LiveStatusService;
use App\Domain\Tracking\Services\TimetableProjector;
use App\Domain\Trains\Models\Train;
use Carbon\CarbonImmutable;

/**
 * Accepts a GPS point a passenger chose to share, after checking it can belong to this train right now.
 * Points are anonymous (HMAC of a random per-journey token) and every check is cheap and local: no provider calls.
 */
class CrowdSampleService
{
    public function __construct(
        private readonly RouteLocator $locator,
        private readonly TimetableProjector $projector,
        private readonly LiveStatusService $live,
        private readonly CellTowerService $cells,
    ) {}

    /**
     * @param  array{token: string, latitude: float, longitude: float, accuracy_m: float, speed_mps: ?float, recorded_at: CarbonImmutable, simulated: bool, cells?: list<array{radio: string, mcc: int, mnc: int, area: int, cid: int}>}  $fix
     * @return array{accepted: bool, reason: ?string}
     */
    public function ingest(Train $train, CarbonImmutable $journeyDate, array $fix, ?CarbonImmutable $now = null): array
    {
        $now ??= RailwayClock::now();
        $config = config('railverse.crowd');
        $reject = fn (string $reason) => ['accepted' => false, 'reason' => $reason];

        if ($fix['simulated']) {
            return $reject('simulated_location');
        }
        $age = $now->getTimestamp() - $fix['recorded_at']->getTimestamp();
        if ($age > $config['max_fix_age_seconds'] || $age < -30) {
            return $reject('stale_fix');
        }
        if ($fix['accuracy_m'] > $config['max_accuracy_m']) {
            return $reject('inaccurate_fix');
        }

        $train->loadMissing('stops.station');
        if ($this->live->phase($journeyDate, $this->projector->project($train, $journeyDate, $now), $now) !== JourneyPhase::Current) {
            return $reject('journey_not_running');
        }

        $located = $this->locator->locate($this->locator->vertices($train, $journeyDate), $fix['latitude'], $fix['longitude']);
        if ($located === null) {
            return $reject('route_unknown');
        }
        if ($located['off_km'] > $config['off_route_km'] + $fix['accuracy_m'] / 1000) {
            return $reject('off_route');
        }
        // Trains run late far more often than early: a point the timetable reaches much later is another train.
        if ($located['scheduled_at'] !== null && $located['scheduled_at']->gt($now->addMinutes($config['max_ahead_minutes']))) {
            return $reject('ahead_of_timetable');
        }

        $journey = TrainJourney::query()->firstOrCreate(
            ['train_id' => $train->id, 'journey_date' => $journeyDate->format('Y-m-d')],
            ['running_status' => RunningStatus::Unknown],
        );
        $contributor = hash_hmac('sha256', $fix['token'], config('app.key').'|crowd|'.$journey->id);

        $previous = CrowdSample::query()->where('journey_id', $journey->id)->where('contributor', $contributor)->latest('received_at')->first();
        if ($previous !== null) {
            if ($now->getTimestamp() - $previous->received_at->getTimestamp() < $config['min_interval_seconds']) {
                return $reject('too_frequent');
            }
            $hours = max(1, $fix['recorded_at']->getTimestamp() - $previous->recorded_at->getTimestamp()) / 3600;
            // 2 km of slack for GPS noise between two fixes.
            if (max(0, abs($located['along_km'] - $previous->along_km) - 2) / $hours > $config['max_speed_kmh']) {
                return $reject('implausible_speed');
            }
        }

        CrowdSample::query()->create([
            'journey_id' => $journey->id,
            'contributor' => $contributor,
            'latitude' => round($fix['latitude'], 6),
            'longitude' => round($fix['longitude'], 6),
            'accuracy_m' => (int) round($fix['accuracy_m']),
            'speed_kmh' => $fix['speed_mps'] !== null ? (int) min($config['max_speed_kmh'], round(max(0, $fix['speed_mps']) * 3.6)) : null,
            'along_km' => round($located['along_km'], 2),
            'recorded_at' => $fix['recorded_at'],
            'received_at' => $now,
        ]);
        // Only points that passed every check teach where cells are heard along the line.
        if (($fix['cells'] ?? []) !== []) {
            $this->cells->record($fix['cells'], $fix['latitude'], $fix['longitude'], $now);
        }

        return ['accepted' => true, 'reason' => null];
    }

    /** Deletes raw points older than the retention period. */
    public function prune(?CarbonImmutable $now = null): int
    {
        $now ??= RailwayClock::now();

        return CrowdSample::query()->where('received_at', '<', $now->subMinutes((int) config('railverse.crowd.retention_minutes')))->delete();
    }
}
