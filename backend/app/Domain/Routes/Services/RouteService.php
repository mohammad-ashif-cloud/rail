<?php

namespace App\Domain\Routes\Services;

use App\Domain\Railway\Support\Geo;
use App\Domain\Stations\Models\Station;
use App\Domain\Trains\Models\Train;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class RouteService
{
    /**
     * Trains calling at $from and later at $to, ordered by departure time from $from.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function between(Station $from, Station $to, int $limit = 100): Collection
    {
        $rows = DB::table('train_routes as a')
            ->join('train_routes as b', function ($join) {
                $join->on('b.train_id', '=', 'a.train_id')->whereColumn('b.sequence', '>', 'a.sequence');
            })
            ->join('trains as t', 't.id', '=', 'a.train_id')
            ->where('a.station_id', $from->id)
            ->where('b.station_id', $to->id)
            ->where('t.is_active', true)
            // Boarding and alighting require scheduled halts, not pass-through timing points.
            ->whereNotNull('a.departure_time')
            ->where(fn ($q) => $q->where('a.halt_minutes', '>', 0)->orWhereNull('a.arrival_time'))
            ->whereNotNull('b.arrival_time')
            ->where(fn ($q) => $q->where('b.halt_minutes', '>', 0)->orWhereNull('b.departure_time'))
            ->select([
                't.train_number', 't.name', 't.train_type',
                'a.departure_time as departs', 'a.day_offset as depart_day',
                'b.arrival_time as arrives', 'b.day_offset as arrive_day',
                DB::raw('(select count(*) from train_routes m where m.train_id = a.train_id and m.sequence > a.sequence and m.sequence < b.sequence and m.halt_minutes > 0) as halts_between'),
            ])
            ->orderBy('a.departure_time')
            ->limit($limit)
            ->get();

        return $rows->map(fn ($r) => [
            'train_number' => $r->train_number,
            'name' => $r->name,
            'train_type' => $r->train_type,
            'departs' => $r->departs ? substr($r->departs, 0, 5) : null,
            'arrives' => $r->arrives ? substr($r->arrives, 0, 5) : null,
            'day_difference' => (int) $r->arrive_day - (int) $r->depart_day,
            'duration_minutes' => $this->duration($r->departs, (int) $r->depart_day, $r->arrives, (int) $r->arrive_day),
            'stops_between' => (int) $r->halts_between,
        ]);
    }

    /**
     * Route geometry and per-stop data for a train (stops must be loaded with stations).
     *
     * @return array<string, mixed>
     */
    public function geometry(Train $train): array
    {
        $coordinates = [];
        $cumulative = 0.0;
        $previous = null;
        $stops = [];

        foreach ($train->stops as $stop) {
            $s = $stop->station;
            $hasCoords = $s?->hasCoordinates() ?? false;
            if ($hasCoords) {
                if ($previous !== null) {
                    $cumulative += Geo::distanceKm($previous[0], $previous[1], $s->latitude, $s->longitude);
                }
                $previous = [$s->latitude, $s->longitude];
                $coordinates[] = [$s->longitude, $s->latitude];
            }
            $stops[] = [
                'sequence' => $stop->sequence,
                'code' => $s?->code,
                'straight_line_km_from_origin' => $hasCoords ? round($cumulative, 1) : null,
            ];
        }

        return [
            'type' => 'Feature',
            'geometry' => ['type' => 'LineString', 'coordinates' => $coordinates],
            'properties' => [
                'train_number' => $train->train_number,
                'stops' => $stops,
                'stations_without_coordinates' => count(array_filter($stops, fn ($s) => $s['straight_line_km_from_origin'] === null)),
                'note' => 'Straight lines between scheduled stops; not surveyed track geometry. Distances are straight-line approximations.',
            ],
        ];
    }

    private function duration(?string $dep, int $depDay, ?string $arr, int $arrDay): ?int
    {
        if (! $dep || ! $arr) {
            return null;
        }
        $toMin = fn (string $t) => ((int) substr($t, 0, 2)) * 60 + (int) substr($t, 3, 2);
        $minutes = ($arrDay - $depDay) * 1440 + $toMin($arr) - $toMin($dep);

        return $minutes >= 0 ? $minutes : $minutes + 1440;
    }
}
