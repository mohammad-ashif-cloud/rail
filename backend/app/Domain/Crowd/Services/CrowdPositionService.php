<?php

namespace App\Domain\Crowd\Services;

use App\Domain\Crowd\Models\CrowdSample;
use App\Domain\Railway\Support\RailwayClock;
use Carbon\CarbonImmutable;

/**
 * A train's position from the phones of passengers who share it: each phone's latest point within the window, and
 * the median of those along the route (one wrong phone cannot move the train). Only this aggregate is ever shown.
 */
class CrowdPositionService
{
    /**
     * @param  list<int>  $journeyIds
     * @return array<int, array{latitude: float, longitude: float, speed_kmh: ?int, contributors: int, reported_at: CarbonImmutable}>
     */
    public function forJourneys(array $journeyIds, ?CarbonImmutable $now = null): array
    {
        if ($journeyIds === []) {
            return [];
        }
        $now ??= RailwayClock::now();
        $samples = CrowdSample::query()
            ->whereIn('journey_id', $journeyIds)
            ->where('received_at', '>=', $now->subMinutes((int) config('railverse.crowd.window_minutes')))
            ->orderBy('received_at')
            ->get(['journey_id', 'contributor', 'latitude', 'longitude', 'speed_kmh', 'along_km', 'recorded_at', 'received_at']);

        $positions = [];
        foreach ($samples->groupBy('journey_id') as $journeyId => $rows) {
            // Latest point per phone (rows are in receiving order).
            $latest = $rows->keyBy('contributor')->values()->sortBy('along_km')->values();
            $median = $latest[intdiv($latest->count() - 1, 2)];
            $speeds = $latest->pluck('speed_kmh')->filter(fn ($s) => $s !== null)->sort()->values();

            $positions[(int) $journeyId] = [
                'latitude' => $median->latitude,
                'longitude' => $median->longitude,
                'speed_kmh' => $speeds->isEmpty() ? null : $speeds[intdiv($speeds->count() - 1, 2)],
                'contributors' => $latest->count(),
                'reported_at' => CarbonImmutable::instance($median->recorded_at),
            ];
        }

        return $positions;
    }

    /** @return list<int> journeys with at least one shared point within the window */
    public function activeJourneyIds(?CarbonImmutable $now = null): array
    {
        $now ??= RailwayClock::now();

        return CrowdSample::query()
            ->where('received_at', '>=', $now->subMinutes((int) config('railverse.crowd.window_minutes')))
            ->distinct()
            ->pluck('journey_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
