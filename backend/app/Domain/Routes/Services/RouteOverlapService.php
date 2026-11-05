<?php

namespace App\Domain\Routes\Services;

use App\Domain\Railway\Support\Geo;
use App\Domain\Trains\Models\Train;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Which other trains run along a meaningful part of a train's route, and in which direction.
 *
 * Method:
 *  1. Chainage: the selected route's along-route distance at each stop, accumulated from straight lines between
 *     consecutive station coordinates (the open dataset has no route kilometres). An approximation of track distance.
 *  2. One indexed query loads every other active train's stops at the selected route's stations.
 *  3. A candidate's shared stops, in its own order, form runs: consecutive shared stops that move the same way
 *     along the selected route, with no off-route stop between them (sequence gap <= 2, allowing one timing point
 *     the selected train does not list) and no more than `max_gap_km` apart.
 *  4. Runs need `min_shared_stations`; a train qualifies with `min_shared_km` and `min_overlap_percent` shared.
 *     One common station never qualifies.
 *
 * Results are cached per train (the timetable changes only on dataset import).
 */
class RouteOverlapService
{
    /**
     * Along-route km of each stop of the train (stops in sequence order, with stations loaded).
     *
     * @return list<float>
     */
    public function chainage(Train $train): array
    {
        $km = [];
        $total = 0.0;
        $previous = null;
        foreach ($train->stops->values() as $stop) {
            $s = $stop->station;
            if ($s?->hasCoordinates()) {
                if ($previous !== null) {
                    $total += Geo::distanceKm($previous[0], $previous[1], $s->latitude, $s->longitude);
                }
                $previous = [$s->latitude, $s->longitude];
            }
            $km[] = round($total, 2);
        }

        return $km;
    }

    /**
     * @return list<array{train_id: int, direction: 'same'|'opposite', runs: list<array{direction: 'same'|'opposite', from: int, to: int, stations: int, km: float}>, shared_km: float, overlap_percent: float, from: int, to: int}>
     *                                                                                                                                                                                                                               `from`/`to` are stop indices on the selected route (along the longest run, in the candidate's travel order)
     */
    public function overlaps(Train $train): array
    {
        $ttl = (int) config('railverse.nearby.overlap_cache_seconds');

        $source = $train->getAttribute('timetable_source') ?? 'dataset';

        return Cache::remember("nearby:overlap:v2:{$train->id}:{$source}", $ttl, fn () => $this->compute($train));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function compute(Train $train): array
    {
        $train->loadMissing('stops.station');
        $stops = $train->stops->values();
        if ($stops->count() < 2) {
            return [];
        }
        $chain = $this->chainage($train);
        $length = max(0.001, end($chain));

        $index = [];
        foreach ($stops as $i => $stop) {
            if ($stop->station_id !== null) {
                $index[$stop->station_id] ??= $i; // first call at a station (loops are rare)
            }
        }

        $minStations = max(2, (int) config('railverse.nearby.min_shared_stations'));
        $minKm = (float) config('railverse.nearby.min_shared_km');
        $minPercent = (float) config('railverse.nearby.min_overlap_percent');
        $maxGapKm = (float) config('railverse.nearby.max_gap_km');

        $rows = DB::table('train_routes')
            ->join('trains', 'trains.id', '=', 'train_routes.train_id')
            ->whereIn('train_routes.station_id', array_keys($index))
            ->where('train_routes.train_id', '<>', $train->id)
            ->where('trains.is_active', true)
            ->orderBy('train_routes.train_id')
            ->orderBy('train_routes.sequence')
            ->get(['train_routes.train_id', 'train_routes.station_id', 'train_routes.sequence']);

        $results = [];
        foreach ($rows->groupBy('train_id') as $trainId => $shared) {
            $runs = $this->runs($shared->all(), $index, $chain, $minStations, $maxGapKm);
            if ($runs === []) {
                continue;
            }
            $sharedKm = round(array_sum(array_column($runs, 'km')), 1);
            $percent = round(min(100, $sharedKm / $length * 100), 1);
            if ($sharedKm < $minKm || $percent < $minPercent) {
                continue;
            }
            usort($runs, fn ($a, $b) => $b['km'] <=> $a['km']);
            $main = $runs[0];
            $results[] = [
                'train_id' => (int) $trainId,
                'direction' => $main['direction'],
                'runs' => $runs,
                'shared_km' => $sharedKm,
                'overlap_percent' => $percent,
                'from' => $main['from'],
                'to' => $main['to'],
            ];
        }

        usort($results, fn ($a, $b) => $b['shared_km'] <=> $a['shared_km']);

        return $results;
    }

    /**
     * @param  list<object{train_id: int, station_id: int, sequence: int}>  $shared  candidate stops at selected-route stations, in candidate order
     * @param  array<int, int>  $index  station id => stop index on the selected route
     * @param  list<float>  $chain
     * @return list<array{direction: 'same'|'opposite', from: int, to: int, stations: int, km: float}>
     */
    private function runs(array $shared, array $index, array $chain, int $minStations, float $maxGapKm): array
    {
        $runs = [];
        $run = [];
        $direction = 0;
        $close = function () use (&$run, &$runs, &$direction, $chain, $minStations) {
            if (count($run) >= $minStations) {
                $from = $run[0];
                $to = $run[count($run) - 1];
                $runs[] = [
                    'direction' => $direction > 0 ? 'same' : 'opposite',
                    'from' => $from,
                    'to' => $to,
                    'stations' => count($run),
                    'km' => round(abs($chain[$to] - $chain[$from]), 1),
                ];
            }
            $run = [];
            $direction = 0;
        };

        $previous = null;
        foreach ($shared as $row) {
            $i = $index[$row->station_id];
            if ($previous !== null) {
                $step = $i <=> $run[count($run) - 1];
                $continues = $step !== 0
                    && ($direction === 0 || $step === $direction)
                    && $row->sequence - $previous->sequence <= 2
                    && abs($chain[$i] - $chain[$run[count($run) - 1]]) <= $maxGapKm;
                if ($continues) {
                    $direction = $step;
                    $run[] = $i;
                    $previous = $row;

                    continue;
                }
                $close();
            }
            $run = [$i];
            $previous = $row;
        }
        $close();

        return $runs;
    }
}
