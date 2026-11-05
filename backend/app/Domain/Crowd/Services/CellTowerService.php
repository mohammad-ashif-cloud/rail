<?php

namespace App\Domain\Crowd\Services;

use App\Domain\Crowd\Models\CellTower;
use App\Domain\Railway\Support\Geo;
use App\Domain\Railway\Support\RailwayClock;
use App\Domain\Trains\Models\Train;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Learns where mobile cells are heard along railway lines, from the cells a phone saw when it shared a GPS point
 * that passed every check in CrowdSampleService. Later, a phone without GPS can be placed approximately from the
 * cells it sees (always as an estimate, never as GPS).
 */
class CellTowerService
{
    /** Few points under-sample a cell's coverage: never claim it is tighter than this. */
    private const MIN_RANGE_KM = 1.0;

    public function __construct(private readonly RouteLocator $locator) {}

    /**
     * Learned cells heard along this train's route, for the app to estimate a position offline when GPS has no fix.
     * Only cells seen often enough over a compact area are offered.
     *
     * @return list<array{radio: string, mcc: int, mnc: int, area: int, cid: int, latitude: float, longitude: float, range_km: float, samples: int}>
     */
    public function alongRoute(Train $train): array
    {
        $crowd = config('railverse.crowd');
        $config = $crowd['cells'];
        $train->loadMissing('stops.station');
        $vertices = $this->locator->vertices($train, RailwayClock::now()->startOfDay());
        if (count($vertices) < 2) {
            return [];
        }
        // Coarse box around the route first (about 0.2° ≈ 20 km of margin), then the exact distance from the line.
        $margin = 0.2;
        $lats = array_column($vertices, 'lat');
        $lngs = array_column($vertices, 'lng');
        $candidates = CellTower::query()
            ->where('samples', '>=', $config['min_samples'])
            ->where('min_latitude', '<=', max($lats) + $margin)->where('max_latitude', '>=', min($lats) - $margin)
            ->where('min_longitude', '<=', max($lngs) + $margin)->where('max_longitude', '>=', min($lngs) - $margin)
            ->orderByDesc('samples')
            ->limit($config['max_per_route'] * 4)
            ->get();

        $cells = [];
        foreach ($candidates as $tower) {
            $spreadKm = Geo::distanceKm($tower->min_latitude, $tower->min_longitude, $tower->max_latitude, $tower->max_longitude);
            if ($spreadKm > $config['max_spread_km']) {
                continue;
            }
            $centre = $tower->centre();
            $rangeKm = max(self::MIN_RANGE_KM, $spreadKm / 2);
            $located = $this->locator->locate($vertices, $centre['latitude'], $centre['longitude']);
            if ($located === null || $located['off_km'] > $crowd['off_route_km'] + $rangeKm) {
                continue;
            }
            $cells[] = [
                'radio' => $tower->radio,
                'mcc' => $tower->mcc,
                'mnc' => $tower->mnc,
                'area' => $tower->area,
                'cid' => $tower->cid,
                'latitude' => round($centre['latitude'], 5),
                'longitude' => round($centre['longitude'], 5),
                'range_km' => round($rangeKm, 1),
                'samples' => $tower->samples,
            ];
            if (count($cells) >= $config['max_per_route']) {
                break;
            }
        }

        return $cells;
    }

    /**
     * @param  list<array{radio: string, mcc: int, mnc: int, area: int, cid: int}>  $cells
     */
    public function record(array $cells, float $latitude, float $longitude, CarbonImmutable $day): int
    {
        $unique = [];
        foreach ($cells as $cell) {
            $unique[implode(':', [$cell['radio'], $cell['mcc'], $cell['mnc'], $cell['area'], $cell['cid']])] = $cell;
        }
        // Fixed-point strings: these go into SQL expressions, never in scientific notation.
        $latitude = sprintf('%.6F', $latitude);
        $longitude = sprintf('%.6F', $longitude);

        DB::transaction(function () use ($unique, $latitude, $longitude, $day) {
            foreach ($unique as $cell) {
                $key = array_intersect_key($cell, array_flip(['radio', 'mcc', 'mnc', 'area', 'cid']));
                CellTower::query()->insertOrIgnore([...$key,
                    'min_latitude' => $latitude, 'max_latitude' => $latitude,
                    'min_longitude' => $longitude, 'max_longitude' => $longitude,
                    'last_seen_on' => $day->format('Y-m-d'),
                ]);
                // Plain SQL CASE instead of LEAST/GREATEST so it runs the same on MySQL and SQLite.
                CellTower::query()->where($key)->update([
                    'samples' => DB::raw('samples + 1'),
                    'latitude_sum' => DB::raw("latitude_sum + {$latitude}"),
                    'longitude_sum' => DB::raw("longitude_sum + {$longitude}"),
                    'min_latitude' => DB::raw("CASE WHEN min_latitude > {$latitude} THEN {$latitude} ELSE min_latitude END"),
                    'max_latitude' => DB::raw("CASE WHEN max_latitude < {$latitude} THEN {$latitude} ELSE max_latitude END"),
                    'min_longitude' => DB::raw("CASE WHEN min_longitude > {$longitude} THEN {$longitude} ELSE min_longitude END"),
                    'max_longitude' => DB::raw("CASE WHEN max_longitude < {$longitude} THEN {$longitude} ELSE max_longitude END"),
                    'last_seen_on' => $day->format('Y-m-d'),
                ]);
            }
        });

        return count($unique);
    }
}
