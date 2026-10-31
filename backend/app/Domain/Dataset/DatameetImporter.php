<?php

namespace App\Domain\Dataset;

use App\Domain\Stations\Models\Station;
use App\Domain\Trains\Models\Train;
use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Imports the datameet/railways open dataset (CC0, collected ≈2016).
 *
 * The dataset is reproduced as-is: no records are synthesised. Placeholder codes (XX-/YY-) are
 * skipped; station codes referenced by schedules but missing from stations.json are created
 * without coordinates using the name the schedule provides.
 */
class DatameetImporter
{
    private const CODE_PATTERN = '/^[A-Z0-9]{1,8}$/';

    private const CLASS_FLAGS = [
        'first_ac' => '1A', 'second_ac' => '2A', 'third_ac' => '3A',
        'sleeper' => 'SL', 'chair_car' => 'CC', 'first_class' => 'FC',
    ];

    private string $source;

    /** @var array<string, int> */
    private array $stationIds = [];

    /** @var Closure(string): void */
    private Closure $log;

    public function __construct()
    {
        $this->source = (string) config('railverse.dataset.key');
        $this->log = fn (string $m) => null;
    }

    /**
     * @param  Closure(string): void  $log
     * @return array<string, int>
     */
    public function import(string $directory, Closure $log): array
    {
        $this->log = $log;

        $stations = $this->importStations($this->read($directory.'/stations.json'));
        $trains = $this->importTrains($this->read($directory.'/trains.json'));
        [$scheduledTrains, $stops] = $this->importSchedules($this->read($directory.'/schedules.json'));

        return [
            'stations' => $stations,
            'trains' => $trains,
            'trains_with_schedules' => $scheduledTrains,
            'stops' => $stops,
            'stations_total' => Station::query()->count(),
        ];
    }

    private function read(string $path): array
    {
        if (! is_file($path)) {
            throw new RuntimeException("Dataset file not found: {$path}. Run railverse:dataset:download first.");
        }
        ($this->log)('Reading '.basename($path).' ('.round(filesize($path) / 1048576, 1).' MB)');
        $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        return is_array($data) ? $data : [];
    }

    private function importStations(array $geojson): int
    {
        $rows = [];
        $now = now();
        foreach ($geojson['features'] ?? [] as $f) {
            $p = $f['properties'] ?? [];
            $code = strtoupper(trim((string) ($p['code'] ?? '')));
            if (! preg_match(self::CODE_PATTERN, $code)) {
                continue;
            }
            $coords = ($f['geometry']['type'] ?? null) === 'Point' ? $f['geometry']['coordinates'] : null;
            $rows[$code] = [
                'code' => $code,
                'name' => $this->clean($p['name'] ?? null, 160) ?? $code,
                'longitude' => is_array($coords) ? round((float) $coords[0], 6) : null,
                'latitude' => is_array($coords) ? round((float) $coords[1], 6) : null,
                'state' => $this->clean($p['state'] ?? null, 80),
                'railway_zone' => $this->clean($p['zone'] ?? null, 12),
                'address' => $this->clean($p['address'] ?? null, 255),
                'city' => null,
                'data_source' => $this->source,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk(array_values($rows), 1000) as $chunk) {
            Station::query()->upsert($chunk, ['code'], ['name', 'latitude', 'longitude', 'state', 'railway_zone', 'address', 'data_source', 'updated_at']);
        }
        $this->refreshStationIds();
        ($this->log)('Stations upserted: '.count($rows));

        return count($rows);
    }

    private function importTrains(array $geojson): int
    {
        $rows = [];
        $now = now();
        foreach ($geojson['features'] ?? [] as $f) {
            $p = $f['properties'] ?? [];
            $number = trim((string) ($p['number'] ?? ''));
            if (! preg_match('/^[0-9A-Z]{4,6}$/', $number)) {
                continue;
            }
            $classes = [];
            foreach (self::CLASS_FLAGS as $flag => $label) {
                if ((int) ($p[$flag] ?? 0) === 1) {
                    $classes[] = $label;
                }
            }
            $duration = isset($p['duration_h']) || isset($p['duration_m'])
                ? ((int) ($p['duration_h'] ?? 0)) * 60 + (int) ($p['duration_m'] ?? 0)
                : null;

            $rows[$number] = [
                'train_number' => $number,
                'name' => $this->clean($p['name'] ?? null, 160) ?? $number,
                'train_type' => $this->clean($p['type'] ?? null, 40),
                'railway_zone' => $this->clean($p['zone'] ?? null, 12),
                'source_station_id' => $this->stationId($p['from_station_code'] ?? null, $p['from_station_name'] ?? null),
                'destination_station_id' => $this->stationId($p['to_station_code'] ?? null, $p['to_station_name'] ?? null),
                'distance_km' => is_numeric($p['distance'] ?? null) && $p['distance'] > 0 ? (int) $p['distance'] : null,
                'duration_minutes' => $duration ?: null,
                'departure_time' => $this->time($p['departure'] ?? null),
                'arrival_time' => $this->time($p['arrival'] ?? null),
                'classes' => json_encode($classes),
                'return_train_number' => $this->clean($p['return_train'] ?? null, 10),
                'is_active' => true,
                'data_source' => $this->source,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk(array_values($rows), 500) as $chunk) {
            Train::query()->upsert($chunk, ['train_number'], array_keys(array_diff_key($chunk[0], ['train_number' => 1, 'created_at' => 1])));
        }
        ($this->log)('Trains upserted: '.count($rows));

        return count($rows);
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function importSchedules(array $schedules): array
    {
        $byTrain = [];
        foreach ($schedules as $s) {
            $number = trim((string) ($s['train_number'] ?? ''));
            if ($number !== '') {
                $byTrain[$number][] = $s;
            }
        }
        unset($schedules);

        $trainIds = Train::query()->pluck('id', 'train_number')->all();
        $now = now();
        $buffer = [];
        $trainCount = 0;
        $stopCount = 0;

        foreach ($byTrain as $number => $stops) {
            $trainId = $trainIds[$number] ?? null;
            if ($trainId === null) {
                $trainId = $this->createTrainFromSchedule((string) $number, $stops);
                if ($trainId === null) {
                    continue;
                }
            }

            usort($stops, fn ($a, $b) => [(int) ($a['day'] ?? 1), $this->time($a['arrival'] ?? null) ?? $this->time($a['departure'] ?? null) ?? '']
                <=> [(int) ($b['day'] ?? 1), $this->time($b['arrival'] ?? null) ?? $this->time($b['departure'] ?? null) ?? '']);

            $sequence = 0;
            $seen = [];
            foreach ($stops as $s) {
                $stationId = $this->stationId($s['station_code'] ?? null, $s['station_name'] ?? null);
                if ($stationId === null || isset($seen[$stationId])) {
                    continue;
                }
                $seen[$stationId] = true;
                $arrival = $this->time($s['arrival'] ?? null);
                $departure = $this->time($s['departure'] ?? null);
                $buffer[] = [
                    'train_id' => $trainId,
                    'station_id' => $stationId,
                    'sequence' => ++$sequence,
                    'day_offset' => max(1, min(10, (int) ($s['day'] ?? 1))),
                    'arrival_time' => $arrival,
                    'departure_time' => $departure,
                    'halt_minutes' => $this->halt($arrival, $departure),
                    'distance_km' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            if ($sequence >= 2) {
                DB::table('train_routes')->where('train_id', $trainId)->delete();
                $trainCount++;
                $stopCount += $sequence;
            } else {
                $buffer = array_slice($buffer, 0, count($buffer) - $sequence);
            }

            if (count($buffer) >= 2000) {
                $this->flush($buffer);
            }
            if ($trainCount % 1000 === 0 && $trainCount > 0) {
                ($this->log)("  schedules: {$trainCount} trains processed");
            }
        }
        $this->flush($buffer);
        ($this->log)("Schedules imported: {$trainCount} trains, {$stopCount} stops");

        return [$trainCount, $stopCount];
    }

    private function flush(array &$buffer): void
    {
        foreach (array_chunk($buffer, 1000) as $chunk) {
            DB::table('train_routes')->insert($chunk);
        }
        $buffer = [];
    }

    private function createTrainFromSchedule(string $number, array $stops): ?int
    {
        if (! preg_match('/^[0-9A-Z]{4,6}$/', $number)) {
            return null;
        }

        return Train::query()->create([
            'train_number' => $number,
            'name' => $this->clean($stops[0]['train_name'] ?? null, 160) ?? $number,
            'is_active' => true,
            'data_source' => $this->source,
        ])->id;
    }

    private function stationId(?string $code, ?string $name): ?int
    {
        $code = strtoupper(trim((string) $code));
        if (! preg_match(self::CODE_PATTERN, $code)) {
            return null;
        }
        if (! isset($this->stationIds[$code])) {
            $this->stationIds[$code] = Station::query()->firstOrCreate(
                ['code' => $code],
                ['name' => $this->clean($name, 160) ?? $code, 'data_source' => $this->source],
            )->id;
        }

        return $this->stationIds[$code];
    }

    private function refreshStationIds(): void
    {
        $this->stationIds = Station::query()->pluck('id', 'code')->all();
    }

    private function time(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $value) ? substr($value.':00', 0, 8) : null;
    }

    private function halt(?string $arrival, ?string $departure): ?int
    {
        if ($arrival === null || $departure === null) {
            return null;
        }
        $toMin = fn (string $t) => ((int) substr($t, 0, 2)) * 60 + (int) substr($t, 3, 2);
        $diff = $toMin($departure) - $toMin($arrival);

        return $diff < 0 ? $diff + 1440 : $diff;
    }

    private function clean(mixed $value, int $max): ?string
    {
        if (! is_string($value) || trim($value) === '' || $value === 'None') {
            return null;
        }

        return mb_substr(trim(preg_replace('/\s+/', ' ', $value)), 0, $max);
    }
}
