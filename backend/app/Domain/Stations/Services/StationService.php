<?php

namespace App\Domain\Stations\Services;

use App\Domain\Railway\Support\Geo;
use App\Domain\Railway\Support\RailwayClock;
use App\Domain\Routes\Models\TrainRoute;
use App\Domain\Stations\Models\Station;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class StationService
{
    /**
     * Code matches rank first, then name prefix, then name contains.
     *
     * @param  array{q: string, state?: ?string, zone?: ?string, per_page?: int}  $filters
     */
    public function search(array $filters): LengthAwarePaginator
    {
        $q = trim($filters['q']);
        $code = strtoupper($q);
        $like = '%'.$this->escapeLike($q).'%';
        $prefix = $this->escapeLike($q).'%';

        return Station::query()
            ->where(fn ($w) => $w->where('code', $code)->orWhere('name', 'like', $like))
            ->when($filters['state'] ?? null, fn ($w, $s) => $w->where('state', $s))
            ->when($filters['zone'] ?? null, fn ($w, $z) => $w->where('railway_zone', strtoupper($z)))
            ->orderByRaw('case when code = ? then 0 when name like ? then 1 else 2 end', [$code, $prefix])
            ->orderBy('name')
            ->paginate($filters['per_page'] ?? 20);
    }

    /**
     * Passenger stations (at least one train halts there) within `$radiusKm` of a point, closest first, with the
     * straight-line distance to the station's dataset coordinates.
     *
     * @return Collection<int, array{station: Station, distance_km: float}>
     */
    public function nearby(float $lat, float $lng, float $radiusKm, int $limit): Collection
    {
        $dLat = $radiusKm / 111.32;
        $kx = cos(deg2rad($lat));
        $dLng = $radiusKm / (111.32 * max($kx, 0.01));

        // Order by an equirectangular distance (portable SQL) and fetch a margin; the great-circle distance below
        // decides inclusion and order.
        return Station::query()
            ->withCoordinates()
            ->whereBetween('latitude', [$lat - $dLat, $lat + $dLat])
            ->whereBetween('longitude', [$lng - $dLng, $lng + $dLng])
            ->whereHas('stops', fn ($q) => $q->halting())
            ->orderByRaw('((latitude - ?) * (latitude - ?)) + ((longitude - ?) * ?) * ((longitude - ?) * ?)', [$lat, $lat, $lng, $kx, $lng, $kx])
            ->orderBy('code')
            ->limit($limit * 2 + 10)
            ->get()
            ->map(fn (Station $s) => ['station' => $s, 'distance_km' => Geo::distanceKm($lat, $lng, $s->latitude, $s->longitude)])
            ->filter(fn ($row) => $row['distance_km'] <= $radiusKm)
            ->sortBy([['distance_km', 'asc'], [fn ($a, $b) => $a['station']->code <=> $b['station']->code]])
            ->take($limit)
            ->values();
    }

    public function findByCode(string $code): ?Station
    {
        return Station::query()->where('code', strtoupper($code))->first();
    }

    /**
     * Scheduled timetable board: trains calling at the station within a local time window.
     *
     * @return array{window: array{from: string, to: string}, departures: Collection<int, array<string, mixed>>}
     */
    public function timetableBoard(Station $station, ?CarbonImmutable $from = null, int $hours = 4): array
    {
        $from ??= CarbonImmutable::now(RailwayClock::timezone());
        $local = $from->setTimezone(RailwayClock::timezone());
        $start = $local->format('H:i:s');
        $end = $local->addHours($hours)->format('H:i:s');
        $wraps = $end < $start;

        $stops = TrainRoute::query()
            ->where('station_id', $station->id)
            ->halting()
            ->with(['train:id,train_number,name,train_type,source_station_id,destination_station_id',
                'train.sourceStation:id,code,name', 'train.destinationStation:id,code,name'])
            ->whereHas('train', fn ($q) => $q->where('is_active', true))
            ->where(function ($w) use ($start, $end, $wraps) {
                $column = 'coalesce(departure_time, arrival_time)';
                $wraps
                    ? $w->whereRaw("$column >= ?", [$start])->orWhereRaw("$column < ?", [$end])
                    : $w->whereRaw("$column >= ? and $column < ?", [$start, $end]);
            })
            ->get();

        $rows = $stops->map(fn (TrainRoute $stop) => [
            'train_number' => $stop->train->train_number,
            'train_name' => $stop->train->name,
            'train_type' => $stop->train->train_type,
            'from' => $stop->train->sourceStation?->only(['code', 'name']),
            'to' => $stop->train->destinationStation?->only(['code', 'name']),
            'scheduled_arrival' => $this->hm($stop->arrival_time),
            'scheduled_departure' => $this->hm($stop->departure_time),
            'halt_minutes' => $stop->halt_minutes,
            'day_offset' => $stop->day_offset,
            'is_origin' => $stop->arrival_time === null,
            'is_destination' => $stop->departure_time === null,
            'sort_key' => $this->sortKey($stop->departure_time ?? $stop->arrival_time, $start),
        ])->sortBy('sort_key')->values()->map(function (array $row) {
            unset($row['sort_key']);

            return $row;
        });

        return [
            'window' => ['from' => substr($start, 0, 5), 'to' => substr($end, 0, 5)],
            'departures' => $rows,
        ];
    }

    private function sortKey(?string $time, string $start): string
    {
        // Times after midnight in a wrapping window sort after the evening ones.
        return ($time !== null && $time < $start ? '1' : '0').$time;
    }

    private function hm(?string $time): ?string
    {
        return $time ? substr($time, 0, 5) : null;
    }

    private function escapeLike(string $value): string
    {
        return addcslashes($value, '%_\\');
    }
}
