<?php

namespace App\Domain\Trains\Services;

use App\Domain\Providers\RailRadar\RailRadarClient;
use App\Domain\Providers\RailRadar\Read;
use App\Domain\Railway\Support\Geo;
use App\Domain\Routes\Models\TrainRoute;
use App\Domain\Stations\Models\Station;
use App\Domain\Trains\Models\Train;
use Illuminate\Database\Eloquent\Collection;

/**
 * The timetable a train page works with: RailRadar's current timetable when it is available (the same cached
 * `trains/{n}` response used for running days and platforms, so no extra provider call), otherwise the open
 * dataset (about 2016). The whole route comes from one source; the two are never mixed stop by stop.
 *
 * The current timetable is applied to an in-memory copy of the train: nothing is written to the database.
 * Stations are matched to ours by code (for coordinates, station pages and stored observations); stations
 * that are not in our data keep the provider's code, name and coordinates.
 */
class CurrentTimetableService
{
    public const DATASET = 'dataset';

    public const PROVIDER = 'railradar';

    public function __construct(private readonly RailRadarClient $client) {}

    /**
     * @return Train the train with `stops` (and `timetable_source`, `timetable_fetched_at`) for the effective timetable
     */
    public function apply(Train $train): Train
    {
        $train->loadMissing(['stops.station', 'sourceStation', 'destinationStation']);
        $train->setAttribute('timetable_source', self::DATASET);
        $train->setAttribute('timetable_fetched_at', null);

        $result = $this->client->trainDetails($train->train_number);
        $stops = $result->ok() ? $this->stops($train, $result->data) : null;
        if ($stops === null) {
            return $train;
        }

        $current = clone $train;
        $current->setRelation('stops', $stops);
        $this->applyDetails($current, $stops, is_array($result->data['train'] ?? null) ? $result->data['train'] : []);
        $current->setAttribute('timetable_source', self::PROVIDER);
        $current->setAttribute('timetable_fetched_at', $result->fetchedAt);

        return $current;
    }

    /**
     * Train details that follow the timetable (origin, destination, times, distance, duration) come from the
     * current timetable as well, so the header never contradicts the route (e.g. a terminus moved since 2016).
     * Other details are only replaced when the provider sent a valid value.
     *
     * @param  Collection<int, TrainRoute>  $stops
     * @param  array<string, mixed>  $details  the provider's `train` object
     */
    private function applyDetails(Train $train, Collection $stops, array $details): void
    {
        $first = $stops->first();
        $last = $stops->last();
        $train->setRelation('sourceStation', $first->station);
        $train->setRelation('destinationStation', $last->station);

        $departs = $first->departure_time;
        $arrives = $last->arrival_time;
        $minutes = fn (string $t) => ((int) substr($t, 0, 2)) * 60 + (int) substr($t, 3, 2);
        $duration = $departs && $arrives ? ((int) $last->day_offset - (int) $first->day_offset) * 1440 + $minutes($arrives) - $minutes($departs) : null;

        $classes = array_values(array_filter(array_map(fn ($c) => Read::str($c, 4), is_array($details['classes'] ?? null) ? $details['classes'] : [])));
        $train->forceFill(array_filter([
            'name' => Read::str($details['name'] ?? null),
            'departure_time' => $departs,
            'arrival_time' => $arrives,
            'distance_km' => $last->distance_km !== null ? (int) round($last->distance_km) : null,
            'duration_minutes' => $duration !== null && $duration > 0 ? $duration : null,
            'classes' => $classes !== [] ? $classes : null,
            'return_train_number' => Read::train($details['returnTrain'] ?? null),
        ], fn ($v) => $v !== null));
    }

    /**
     * In-memory stops from the provider's route, or null when it is unusable (then the dataset is used).
     *
     * @return Collection<int, TrainRoute>|null
     */
    private function stops(Train $train, mixed $data): ?Collection
    {
        $route = is_array($data) ? Read::list($data['route'] ?? null) : [];
        if (count($route) < 2) {
            return null;
        }

        $codes = array_values(array_filter(array_map(fn ($s) => Read::code($s['station']['code'] ?? null), $route)));
        if (count($codes) !== count($route)) {
            return null; // a stop without a station code: do not guess
        }
        $known = Station::query()->whereIn('code', $codes)->get()->keyBy('code');

        $stops = new Collection;
        $last = count($route) - 1;
        foreach ($route as $i => $s) {
            $sequence = Read::int($s['sequence'] ?? null, 0);
            $arrival = $i === 0 ? null : Read::clock($s['arrival'] ?? null);
            $departure = $i === $last ? null : Read::clock($s['departure'] ?? null);
            if ($sequence === null || ($arrival === null && $departure === null)) {
                return null;
            }
            $arrivalDay = Read::int($s['arrivalDay'] ?? null, 1, 7);
            $departureDay = Read::int($s['departureDay'] ?? null, 1, 7);

            $stop = new TrainRoute;
            $stop->forceFill([
                // Negative keys: unique in memory, never confused with stored rows (Model::is() compares keys).
                'id' => -($i + 1),
                'train_id' => $train->id,
                'station_id' => $known[$codes[$i]]->id ?? null,
                'sequence' => $sequence,
                'day_offset' => $arrivalDay ?? $departureDay ?? 1,
                'arrival_time' => $arrival ? $arrival.':00' : null,
                'departure_time' => $departure ? $departure.':00' : null,
                'halt_minutes' => $this->halt($arrival, $arrivalDay, $departure, $departureDay),
                'distance_km' => Read::float($s['distance'] ?? null, 0, 6000),
            ]);
            $stop->setRelation('station', $this->station($codes[$i], $s['station'], $known[$codes[$i]] ?? null));
            $stops->push($stop);
        }

        return $stops;
    }

    /**
     * @param  array<string, mixed>  $provider
     */
    private function station(string $code, array $provider, ?Station $known): Station
    {
        $lat = Read::float($provider['lat'] ?? null);
        $lng = Read::float($provider['lng'] ?? null);
        $providerCoords = Geo::withinIndia($lat, $lng);

        $station = new Station;
        $station->forceFill([
            'id' => $known?->id,
            'code' => $code,
            'name' => Read::str($provider['name'] ?? null) ?? $known?->name ?? $code,
            // Our coordinates when we have them (so positions match the rest of RailVerse), else the provider's.
            'latitude' => $known?->hasCoordinates() ? $known->latitude : ($providerCoords ? $lat : null),
            'longitude' => $known?->hasCoordinates() ? $known->longitude : ($providerCoords ? $lng : null),
            'state' => $known?->state,
        ]);
        $station->exists = $known !== null;

        return $station;
    }

    private function halt(?string $arrival, ?int $arrivalDay, ?string $departure, ?int $departureDay): ?int
    {
        if ($arrival === null || $departure === null) {
            return null;
        }
        $minutes = fn (string $t) => ((int) substr($t, 0, 2)) * 60 + (int) substr($t, 3, 2);
        $halt = (($departureDay ?? 1) - ($arrivalDay ?? 1)) * 1440 + $minutes($departure) - $minutes($arrival);

        return $halt < 0 ? $halt + 1440 : $halt;
    }
}
