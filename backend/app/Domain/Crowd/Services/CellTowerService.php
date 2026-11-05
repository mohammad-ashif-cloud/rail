<?php

namespace App\Domain\Crowd\Services;

use App\Domain\Crowd\Models\CellTower;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Learns where mobile cells are heard along railway lines, from the cells a phone saw when it shared a GPS point
 * that passed every check in CrowdSampleService. Later, a phone without GPS can be placed approximately from the
 * cells it sees (always as an estimate, never as GPS).
 */
class CellTowerService
{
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
