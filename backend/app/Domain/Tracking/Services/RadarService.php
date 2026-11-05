<?php

namespace App\Domain\Tracking\Services;

use App\Domain\Providers\Models\RailwayProvider;
use App\Domain\Providers\Services\ProviderManager;
use App\Domain\Railway\Enums\LocationType;
use App\Domain\Railway\Support\Geo;
use App\Domain\Railway\Support\RailwayClock;
use App\Domain\Routes\Models\TrainRoute;
use App\Domain\Stations\Models\Station;
use App\Domain\Tracking\Models\TrainLiveStatus;
use App\Domain\Trains\Models\Train;
use App\Domain\Trains\Support\TrainClassifier;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class RadarService
{
    /** Consecutive stops further apart than this are treated as data errors and not drawn. */
    private const MAX_EDGE_KM = 800;

    public function __construct(
        private readonly ProviderManager $providers,
        private readonly FreshnessEvaluator $freshness,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function overview(): array
    {
        $counts = Cache::remember('radar:overview:counts', 300, fn () => [
            'stations' => Station::query()->count(),
            'stations_with_coordinates' => Station::query()->withCoordinates()->count(),
            'trains' => Train::query()->where('is_active', true)->count(),
            'scheduled_stops' => TrainRoute::query()->count(),
        ]);

        $since = RailwayClock::now()->subMinutes((int) config('railverse.radar_window_minutes'));
        $tracked = TrainLiveStatus::query()
            ->where('last_reported_at', '>=', $since)
            ->select('location_type', DB::raw('count(*) as total'))
            ->groupBy('location_type')
            ->pluck('total', 'location_type');

        return [
            'network' => $counts,
            'tracked_journeys' => collect(LocationType::cases())
                ->mapWithKeys(fn (LocationType $t) => [$t->value => (int) ($tracked[$t->value] ?? 0)])
                ->all(),
            'live_provider_available' => $this->providers->hasLiveProvider(),
            'providers' => $this->providerSummaries(),
            'dataset' => [
                'name' => config('railverse.dataset.name'),
                'license' => config('railverse.dataset.license'),
                'url' => config('railverse.dataset.url'),
                'collected' => config('railverse.dataset.collected'),
                'imported' => $counts['stations'] > 0,
            ],
            'generated_at' => RailwayClock::now()->toIso8601String(),
        ];
    }

    /**
     * Provider-backed journey positions within the radar window. Never timetable guesses.
     *
     * @param  array{type?: ?string, limit?: int}  $filters
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function trains(array $filters = []): array
    {
        $since = RailwayClock::now()->subMinutes((int) config('railverse.radar_window_minutes'));

        $query = TrainLiveStatus::query()
            ->whereNotNull('train_live_status.latitude')
            ->whereNotNull('train_live_status.longitude')
            ->where('train_live_status.last_reported_at', '>=', $since)
            ->join('train_journeys', 'train_journeys.id', '=', 'train_live_status.journey_id')
            ->join('trains', 'trains.id', '=', 'train_journeys.train_id')
            ->leftJoin('railway_providers', 'railway_providers.id', '=', 'train_live_status.provider_id')
            ->leftJoin('stations as next_station', 'next_station.id', '=', 'train_live_status.next_station_id')
            ->select([
                'trains.train_number', 'trains.name', 'trains.train_type',
                'train_journeys.journey_date', 'train_journeys.running_status',
                'train_live_status.latitude', 'train_live_status.longitude', 'train_live_status.location_type',
                'train_live_status.delay_minutes', 'train_live_status.speed_kmh', 'train_live_status.last_reported_at',
                'train_live_status.next_scheduled_arrival',
                'railway_providers.key as provider_key', 'railway_providers.name as provider_name',
                'next_station.code as next_station_code', 'next_station.name as next_station_name',
            ])
            ->orderByDesc('train_live_status.last_reported_at')
            ->limit(min(5000, $filters['limit'] ?? 3000));

        if (! empty($filters['type'])) {
            $query->where('trains.train_type', $filters['type']);
        }

        $now = RailwayClock::now();
        $demoKeys = collect($this->providers->adapters())->filter->isDemo()->keys()->all();
        $rows = $query->get();

        $data = $rows->map(function (TrainLiveStatus $row) use ($now, $demoKeys) {
            $isDemo = in_array($row->provider_key, $demoKeys, true);
            $class = TrainClassifier::classify($row->train_type, $row->name);
            // Only the provider's own timetable is used here; the open-dataset fallback needs the full route (see LiveStatusService).
            $scheduledNext = $row->next_station_code !== null ? $row->next_scheduled_arrival : null;
            $expectedNext = $scheduledNext && $row->delay_minutes !== null && ! $isDemo ? $scheduledNext->addMinutes($row->delay_minutes) : null;

            return [
                'train_number' => $row->train_number,
                'name' => $row->name,
                'train_type' => $row->train_type,
                'category' => $class['category']->value,
                'category_basis' => $class['basis'],
                'journey_date' => substr((string) $row->journey_date, 0, 10),
                'running_status' => $row->running_status,
                'latitude' => $row->latitude,
                'longitude' => $row->longitude,
                'location_type' => $row->location_type->value,
                'delay_minutes' => $row->delay_minutes,
                'speed_kmh' => $row->speed_kmh,
                'next_station_code' => $row->next_station_code,
                'next_station_name' => $row->next_station_name,
                'next_scheduled_arrival' => RailwayClock::local($scheduledNext),
                'next_expected_arrival' => RailwayClock::local($expectedNext),
                'provider_key' => $row->provider_key,
                'provider_name' => $row->provider_name,
                'is_demo' => $isDemo,
                'last_reported_at' => $row->last_reported_at?->toIso8601String(),
                'freshness' => $this->freshness->evaluate($row->last_reported_at, $row->location_type, $now),
            ];
        })->values()->all();

        return [
            'data' => $data,
            'meta' => [
                'count' => count($data),
                'has_demo_data' => collect($data)->contains('is_demo', true),
                'live_provider_available' => $this->providers->hasLiveProvider(),
                'window_minutes' => (int) config('railverse.radar_window_minutes'),
                'generated_at' => $now->toIso8601String(),
            ],
        ];
    }

    /**
     * Compact network for the globe: stations with coordinates, and de-duplicated connections
     * between consecutive scheduled stops (straight lines, not surveyed track geometry).
     *
     * @return array<string, mixed>
     */
    public function network(): array
    {
        $version = Cache::remember('radar:network:version', 300, fn () => md5(implode('|', [
            Station::query()->count(),
            Station::query()->max('updated_at'),
            TrainRoute::query()->count(),
        ])));

        return Cache::remember('radar:network:'.$version, now()->addDay(), function () {
            $stations = Station::query()
                ->withCoordinates()
                ->orderBy('id')
                ->get(['id', 'code', 'name', 'latitude', 'longitude', 'state']);

            $index = [];
            $coords = [];
            $list = [];
            foreach ($stations as $i => $s) {
                $index[$s->id] = $i;
                $coords[$i] = [$s->latitude, $s->longitude];
                $list[] = [$s->code, $s->name, round($s->latitude, 4), round($s->longitude, 4)];
            }

            $traffic = DB::table('train_routes as stop')
                ->selectRaw('station_id, count(*) as total')
                ->groupBy('station_id')
                ->pluck('total', 'station_id');
            $stationTraffic = [];
            foreach ($index as $id => $i) {
                $stationTraffic[$i] = (int) ($traffic[$id] ?? 0);
            }

            $pairs = DB::table('train_routes as a')
                ->join('train_routes as b', function ($join) {
                    $join->on('b.train_id', '=', 'a.train_id')->whereColumn('b.sequence', '=', DB::raw('a.sequence + 1'));
                })
                ->selectRaw('a.station_id as s1, b.station_id as s2, count(*) as total')
                ->groupBy('a.station_id', 'b.station_id')
                ->get();

            $edges = [];
            foreach ($pairs as $p) {
                if (! isset($index[$p->s1], $index[$p->s2]) || $p->s1 === $p->s2) {
                    continue;
                }
                $a = min($index[$p->s1], $index[$p->s2]);
                $b = max($index[$p->s1], $index[$p->s2]);
                $key = $a.':'.$b;
                if (isset($edges[$key])) {
                    $edges[$key][2] += (int) $p->total;

                    continue;
                }
                if (Geo::distanceKm($coords[$a][0], $coords[$a][1], $coords[$b][0], $coords[$b][1]) > self::MAX_EDGE_KM) {
                    continue;
                }
                $edges[$key] = [$a, $b, (int) $p->total];
            }

            return [
                'stations' => $list,
                'station_traffic' => array_values($stationTraffic),
                'edges' => array_values($edges),
                'fields' => [
                    'stations' => ['code', 'name', 'latitude', 'longitude'],
                    'edges' => ['station_index_a', 'station_index_b', 'scheduled_services'],
                ],
                'notes' => [
                    'Edges are straight connections between consecutive scheduled stops, not surveyed track geometry.',
                ],
                'source' => config('railverse.dataset.name'),
            ];
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function providerSummaries(): array
    {
        return RailwayProvider::query()->orderBy('priority')->get()->map(function (RailwayProvider $p) {
            $adapter = $this->providers->adapter($p->key);

            return [
                'key' => $p->key,
                'name' => $p->name,
                'is_active' => $p->is_active,
                'is_configured' => (bool) $adapter?->isConfigured(),
                'is_demo' => (bool) $adapter?->isDemo(),
                'circuit_open' => $this->providers->circuitOpen($p),
                'last_success_at' => $p->last_success_at?->toIso8601String(),
            ];
        })->all();
    }
}
