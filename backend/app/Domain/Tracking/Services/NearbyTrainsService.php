<?php

namespace App\Domain\Tracking\Services;

use App\Domain\Providers\Services\ProviderManager;
use App\Domain\Railway\Enums\JourneyPhase;
use App\Domain\Railway\Enums\LocationType;
use App\Domain\Railway\Enums\RunningStatus;
use App\Domain\Railway\Support\Geo;
use App\Domain\Railway\Support\RailwayClock;
use App\Domain\Routes\Models\TrainRoute;
use App\Domain\Routes\Services\RouteOverlapService;
use App\Domain\Stations\Models\Station;
use App\Domain\Tracking\Models\TrainLiveStatus;
use App\Domain\Trains\Models\Train;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Other trains on a train's route right now: ahead, behind, or travelling the opposite way.
 *
 * Positions, strongest first, and never invented:
 *  1. A stored provider observation of a journey in progress, no older than the "stale" threshold.
 *     These come from tracking sync and earlier page views: no provider call is made per candidate.
 *  2. Otherwise a timetable projection (LocationType::Scheduled), clearly labelled; running days are unverified.
 *  3. Otherwise no position ("unknown").
 *
 * Ahead/behind is decided by along-route progress (chainage on the selected route), never by comparing
 * coordinates. A distance between two trains is only given when both positions come from the provider.
 */
class NearbyTrainsService
{
    /** Earlier start dates checked for a journey still under way (multi-day services). */
    private const LOOKBACK_DAYS = 2;

    public function __construct(
        private readonly LiveStatusService $live,
        private readonly RouteOverlapService $overlaps,
        private readonly TimetableProjector $projector,
        private readonly FreshnessEvaluator $freshness,
        private readonly ProviderManager $providers,
        private readonly DisruptionService $disruptions,
    ) {}

    /**
     * @param  'all'|'same'|'opposite'  $direction
     * @return array{selected_train: array<string, mixed>, nearby_trains: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function forTrain(Train $train, CarbonImmutable $journeyDate, int $limit = 20, string $direction = 'all', ?CarbonImmutable $now = null): array
    {
        $now ??= RailwayClock::now();
        $train->loadMissing(['stops.station', 'sourceStation', 'destinationStation']);
        $limit = max(1, min($limit, (int) config('railverse.nearby.max_results')));

        $status = $this->live->forTrain($train, $journeyDate, $now);
        $selected = [
            'number' => $train->train_number,
            'name' => $train->name,
            'journey_date' => $journeyDate->format('Y-m-d'),
            'direction' => 'forward',
            'from' => $this->station($train->sourceStation),
            'to' => $this->station($train->destinationStation),
            'position' => null,
        ];

        if ($status['phase'] !== JourneyPhase::Current->value) {
            return $this->empty($selected, 'not_current', $now, $status['phase'] === JourneyPhase::Future->value
                ? 'Nearby trains are shown for a journey in progress. This journey has not started yet.'
                : 'Nearby trains are shown for a journey in progress. This journey date is in the past.');
        }

        $chain = $this->overlaps->chainage($train);
        $stops = $train->stops->values();
        $index = [];
        foreach ($stops as $i => $stop) {
            if ($stop->station_id !== null) {
                $index[$stop->station_id] ??= $i;
            }
        }

        $selectedKm = $this->selectedKm($status, $stops, $chain);
        $selected['position'] = [
            'source' => $status['location']['type'],
            'basis' => $status['timeline_basis'],
            'latitude' => $status['location']['latitude'],
            'longitude' => $status['location']['longitude'],
            'route_km' => $selectedKm,
            'is_demo' => (bool) ($status['provider']['is_demo'] ?? false),
        ];
        $selectedSource = $selectedKm === null ? null : ($status['provider'] && ! $selected['position']['is_demo']
            && in_array($status['location']['type'], [LocationType::Reported->value, LocationType::Estimated->value], true) ? 'provider' : 'timetable');

        $candidates = array_slice($this->overlaps->overlaps($train), 0, (int) config('railverse.nearby.max_candidates'));
        if ($direction !== 'all') {
            $candidates = array_values(array_filter($candidates, fn ($c) => $c['direction'] === $direction));
        }
        $ids = array_column($candidates, 'train_id');
        $observed = $this->observations($ids, $now);
        // Phase 1: journey windows from a compact, cached read. Phase 2: full timetables (needed to project a
        // position) only for trains that can be under way now; hydrating every candidate's stops is slow.
        $this->windows = $this->journeyWindows($ids);
        $active = array_values(array_filter($ids, fn ($id) => isset($observed[$id]) || $this->underWayOnAnyDate($id, $now)));
        $trains = Train::query()
            ->select(['id', 'train_number', 'name', 'source_station_id', 'destination_station_id'])
            ->with(['sourceStation:id,code,name', 'destinationStation:id,code,name'])
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');
        $trains->only($active)->load([
            'stops' => fn ($q) => $q->select(['id', 'train_id', 'station_id', 'sequence', 'day_offset', 'arrival_time', 'departure_time', 'halt_minutes']),
            'stops.station:id,code,name,latitude,longitude',
        ]);
        $cancelled = $this->cancelledJourneys();

        $items = [];
        foreach ($candidates as $overlap) {
            $other = $trains[$overlap['train_id']] ?? null;
            if ($other === null) {
                continue;
            }
            $position = $this->position($other, $observed[$other->id] ?? null, $now);
            if ($position && isset($cancelled[$other->train_number.'|'.$position['journey_date']])) {
                continue; // confirmed cancelled for that journey
            }
            $items[] = $this->item($other, $overlap, $position, $index, $chain, $stops, $selectedKm, $selectedSource);
        }

        $items = $this->rank($items, $selectedKm);
        $total = count($items);
        $items = array_slice($items, 0, $limit);
        $sources = array_values(array_unique(array_filter(array_map(fn ($i) => $i['position']['source'] ?? null, $items))));

        return [
            'selected_train' => $selected,
            'nearby_trains' => $items,
            'meta' => [
                'status' => $selectedKm === null ? 'selected_position_unknown' : 'ok',
                'message' => $selectedKm === null
                    ? 'This train\'s own position is unknown, so other trains cannot be placed ahead or behind it.'
                    : null,
                'position_accuracy' => match (true) {
                    $sources === [] => 'none',
                    count($sources) > 1 => 'mixed',
                    default => $sources[0],
                },
                'counts' => array_count_values(array_column($items, 'relative_position')),
                'matching_trains' => $total,
                'candidates_considered' => count($candidates),
                'limit' => $limit,
                'thresholds' => [
                    'min_shared_stations' => (int) config('railverse.nearby.min_shared_stations'),
                    'min_shared_km' => (float) config('railverse.nearby.min_shared_km'),
                    'min_overlap_percent' => (float) config('railverse.nearby.min_overlap_percent'),
                    'stale_after_seconds' => (int) config('railverse.freshness.stale_seconds'),
                ],
                'notes' => [
                    'Along-route distances are approximated from station coordinates; they are not surveyed track distances.',
                    'Provider positions are stored observations (from tracking and earlier views); no live request is made per train.',
                    'Timetable projections assume on-time running, and running days are not verified: such a train may not be running today.',
                ],
                'generated_at' => $now->setTimezone(RailwayClock::timezone())->toIso8601String(),
            ],
        ];
    }

    /**
     * The selected train's along-route km from its own journey status (null when it cannot be placed).
     *
     * @param  array<string, mixed>  $status
     * @param  Collection<int, TrainRoute>  $stops
     * @param  list<float>  $chain
     */
    private function selectedKm(array $status, Collection $stops, array $chain): ?float
    {
        if ($status['running_status'] === RunningStatus::NotStarted->value) {
            return 0.0;
        }
        if ($status['running_status'] === RunningStatus::Completed->value) {
            return end($chain) ?: 0.0;
        }
        $current = null;
        foreach ($status['stops'] as $i => $s) {
            if ($s['state'] === 'current') {
                $current = $i;
            }
        }
        if ($current === null) {
            return null;
        }
        $km = $chain[$current];
        // Between two stops: place it by its (estimated or projected) coordinates on the segment.
        if ($status['segment'] !== null && isset($chain[$current + 1])) {
            $f = $this->fraction($stops[$current]->station, $stops[$current + 1]->station, $status['location']['latitude'], $status['location']['longitude']);
            $km += ($chain[$current + 1] - $chain[$current]) * $f;
        }

        return round($km, 1);
    }

    /**
     * Latest fresh provider observation per train, for journeys in progress. One query for all candidates.
     *
     * @param  list<int>  $trainIds
     * @return array<int, TrainLiveStatus>
     */
    private function observations(array $trainIds, CarbonImmutable $now): array
    {
        if ($trainIds === []) {
            return [];
        }
        $since = $now->subSeconds((int) config('railverse.freshness.stale_seconds'));

        return TrainLiveStatus::query()
            ->join('train_journeys', 'train_journeys.id', '=', 'train_live_status.journey_id')
            ->whereIn('train_journeys.train_id', $trainIds)
            ->whereIn('train_journeys.running_status', [RunningStatus::Running->value, RunningStatus::AtStation->value])
            ->where('train_live_status.last_reported_at', '>=', $since)
            ->orderBy('train_live_status.last_reported_at')
            ->with(['provider', 'lastStation', 'nextStation'])
            ->get(['train_live_status.*', 'train_journeys.train_id', 'train_journeys.journey_date as observed_journey_date'])
            ->keyBy('train_id') // later (newer) rows win
            ->all();
    }

    /**
     * Journeys confirmed cancelled (train number|journey date), from the shared cached exceptions list.
     *
     * @return array<string, true>
     */
    private function cancelledJourneys(): array
    {
        // The same cached list the train page loads (type=all): no extra provider call.
        $list = $this->disruptions->list();
        $out = [];
        foreach ($list['data']['trains'] ?? [] as $d) {
            if (($d['primary_type'] ?? null) === 'CANCELLED' && $d['journey_date']) {
                $out[$d['number'].'|'.$d['journey_date']] = true;
            }
        }

        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function position(Train $train, ?TrainLiveStatus $observed, CarbonImmutable $now): ?array
    {
        if ($observed !== null && $observed->latitude !== null && $observed->longitude !== null) {
            $isDemo = (bool) ($observed->provider && $this->providers->adapter($observed->provider->key)?->isDemo());

            return [
                'journey_date' => substr((string) $observed->getAttribute('observed_journey_date'), 0, 10),
                'latitude' => $observed->latitude,
                'longitude' => $observed->longitude,
                // Demo data is a timetable projection whatever it was stored as.
                'source' => $isDemo ? LocationType::Scheduled->value : $observed->location_type->value,
                'label' => $isDemo ? 'DEMO timetable projection' : $observed->location_type->label(),
                'is_demo' => $isDemo,
                'provider' => $observed->provider?->name,
                'updated_at' => $observed->last_reported_at?->toIso8601String(),
                'freshness' => $this->freshness->evaluate($observed->last_reported_at, $observed->location_type, $now),
                'last_station_id' => $observed->last_station_id,
                'next_station_id' => $observed->next_station_id,
                'last_station' => $this->station($observed->lastStation),
                'next_station' => $this->station($observed->nextStation),
                'at_station' => false,
            ];
        }

        if (! $train->relationLoaded('stops')) {
            return null; // cannot be under way now (see journeyWindows)
        }

        // Timetable projection for the most recent start date whose journey would be under way now.
        $today = RailwayClock::today();
        for ($d = 0; $d <= self::LOOKBACK_DAYS; $d++) {
            $date = $today->subDays($d);
            if (! $this->mayBeUnderWay($train, $date, $now)) {
                continue;
            }
            $p = $this->projector->project($train, $date, $now);
            if (in_array($p->status, [RunningStatus::Running, RunningStatus::AtStation], true) && $p->hasPosition()) {
                return [
                    'journey_date' => $date->format('Y-m-d'),
                    'latitude' => $p->latitude,
                    'longitude' => $p->longitude,
                    'source' => LocationType::Scheduled->value,
                    'label' => LocationType::Scheduled->label(),
                    'is_demo' => false,
                    'provider' => null,
                    'updated_at' => null,
                    'freshness' => $this->freshness->evaluate(null, LocationType::Scheduled),
                    'last_station_id' => $p->lastStop?->station_id,
                    'next_station_id' => $p->status === RunningStatus::AtStation ? $p->lastStop?->station_id : $p->nextStop?->station_id,
                    'last_station' => $this->station($p->lastStop?->station),
                    'next_station' => $this->station($p->nextStop?->station),
                    'at_station' => $p->status === RunningStatus::AtStation,
                ];
            }
        }

        return null;
    }

    /**
     * Cheap pre-check before a full projection: is `now` within this start date's journey window?
     */
    private function mayBeUnderWay(Train $train, CarbonImmutable $date, CarbonImmutable $now): bool
    {
        $window = $this->windows[$train->id] ?? null;
        if ($window === null) {
            return false;
        }
        $midnight = RailwayClock::at($date, 1, '00:00')->getTimestamp();
        $t = $now->getTimestamp();

        return $t >= $midnight + $window[0] * 60 && $t <= $midnight + $window[1] * 60;
    }

    private function underWayOnAnyDate(int $trainId, CarbonImmutable $now): bool
    {
        $window = $this->windows[$trainId] ?? null;
        if ($window === null) {
            return false;
        }
        $today = RailwayClock::today();
        for ($d = 0; $d <= self::LOOKBACK_DAYS; $d++) {
            $midnight = RailwayClock::at($today->subDays($d), 1, '00:00')->getTimestamp();
            if ($now->getTimestamp() >= $midnight + $window[0] * 60 && $now->getTimestamp() <= $midnight + $window[1] * 60) {
                return true;
            }
        }

        return false;
    }

    /** @var array<int, array{0: int, 1: int}|null> */
    private array $windows = [];

    /**
     * Journey windows per train, cached (timetables change only on dataset import). Missing ones are computed
     * from one compact query (no model hydration).
     *
     * @param  list<int>  $ids
     * @return array<int, array{0: int, 1: int}|null>
     */
    private function journeyWindows(array $ids): array
    {
        $ttl = (int) config('railverse.nearby.overlap_cache_seconds');
        $key = fn (int $id) => "nearby:window:v1:{$id}";
        $cached = $ids === [] ? [] : Cache::many(array_map($key, $ids));
        $windows = [];
        $missing = [];
        foreach ($ids as $id) {
            $hit = $cached[$key($id)] ?? null;
            if (is_array($hit)) {
                $windows[$id] = $hit === [] ? null : $hit;
            } else {
                $missing[] = $id;
            }
        }
        if ($missing !== []) {
            $rows = DB::table('train_routes')->whereIn('train_id', $missing)->orderBy('train_id')->orderBy('sequence')
                ->get(['train_id', 'day_offset', 'arrival_time', 'departure_time'])->groupBy('train_id');
            $store = [];
            foreach ($missing as $id) {
                $windows[$id] = $this->journeyMinutes($rows[$id] ?? []);
                $store[$key($id)] = $windows[$id] ?? [];
            }
            Cache::putMany($store, $ttl);
        }

        return $windows;
    }

    /**
     * First departure and last arrival in minutes after the start date's midnight, with the same monotonic
     * roll-forward as TimetableProjector::timeline() (dataset day offsets sometimes lag a midnight crossing).
     *
     * @param  iterable<object{day_offset: ?int, arrival_time: ?string, departure_time: ?string}>  $stops  in sequence order
     * @return array{0: int, 1: int}|null
     */
    private function journeyMinutes(iterable $stops): ?array
    {
        $first = null;
        $previous = null;
        foreach ($stops as $stop) {
            foreach ([$stop->arrival_time, $stop->departure_time] as $time) {
                if ($time === null) {
                    continue;
                }
                [$h, $m] = array_map('intval', explode(':', $time));
                $minute = (max(1, (int) $stop->day_offset) - 1) * 1440 + $h * 60 + $m;
                for ($i = 0; $i < 3 && $previous !== null && $minute < $previous; $i++) {
                    $minute += 1440;
                }
                $first ??= $minute;
                $previous = $minute;
            }
        }

        return $first !== null && $previous > $first ? [$first, $previous] : null;
    }

    /**
     * @param  array<string, mixed>  $overlap
     * @param  array<string, mixed>|null  $position
     * @param  array<int, int>  $index
     * @param  list<float>  $chain
     * @param  Collection<int, TrainRoute>  $stops
     * @return array<string, mixed>
     */
    private function item(Train $other, array $overlap, ?array $position, array $index, array $chain, Collection $stops, ?float $selectedKm, ?string $selectedSource): array
    {
        $from = $stops[$overlap['from']]->station;
        $to = $stops[$overlap['to']]->station;
        $km = $position ? $this->candidateKm($position, $overlap, $index, $chain, $stops) : null;

        $relative = 'unknown';
        $reason = null;
        $approaching = null;
        $distance = null;
        $comparison = null;
        if ($position === null) {
            $reason = 'no_position';
        } elseif ($km === null) {
            $reason = 'off_shared_route';
        } elseif ($selectedKm === null) {
            $reason = 'selected_position_unknown';
        } else {
            $diff = $km - $selectedKm;
            if ($overlap['direction'] === 'same') {
                $relative = abs($diff) < 0.5 ? 'level' : ($diff > 0 ? 'ahead' : 'behind');
            } else {
                $relative = 'opposite';
                // Moving towards lower chainage: still ahead of us means it is coming towards us.
                $approaching = $diff > 0.5 ? true : ($diff < -0.5 ? false : null);
            }
            $candidateSource = ! $position['is_demo'] && in_array($position['source'], [LocationType::Reported->value, LocationType::Estimated->value], true) ? 'provider' : 'timetable';
            $comparison = $candidateSource === $selectedSource ? $candidateSource : 'mixed';
            if ($comparison === 'provider') {
                $distance = round(abs($diff), 1);
            }
        }

        return [
            'number' => $other->train_number,
            'name' => $other->name,
            'from' => $this->station($other->sourceStation),
            'to' => $this->station($other->destinationStation),
            'journey_date' => $position['journey_date'] ?? null,
            'direction' => $overlap['direction'],
            'relative_position' => $relative,
            'approaching' => $approaching,
            'unknown_reason' => $reason,
            'position' => $position ? [
                'latitude' => $position['latitude'],
                'longitude' => $position['longitude'],
                'source' => $position['source'],
                'label' => $position['label'],
                'is_demo' => $position['is_demo'],
                'provider' => $position['provider'],
                'updated_at' => $position['updated_at'],
                'freshness' => $position['freshness'],
                'last_station' => $position['last_station'],
                'next_station' => $position['at_station'] ? null : $position['next_station'],
                'at_station' => $position['at_station'],
                'route_km' => $km,
                // Between two stations the train could be anywhere on that segment.
                'uncertainty_km' => $this->uncertainty($position, $index, $chain),
            ] : null,
            'comparison_basis' => $comparison,
            'distance_from_selected_km' => $distance,
            'shared_route' => [
                'start_station' => $this->station($from),
                'end_station' => $this->station($to),
                'shared_km' => $overlap['shared_km'],
                'overlap_percent' => $overlap['overlap_percent'],
                'segments' => count($overlap['runs']),
            ],
        ];
    }

    /**
     * Along-route km of a candidate's position on the selected route, when it is on a shared run.
     *
     * @param  array<string, mixed>  $position
     * @param  array<string, mixed>  $overlap
     * @param  array<int, int>  $index
     * @param  list<float>  $chain
     * @param  Collection<int, TrainRoute>  $stops
     */
    private function candidateKm(array $position, array $overlap, array $index, array $chain, Collection $stops): ?float
    {
        $li = $position['last_station_id'] !== null ? ($index[$position['last_station_id']] ?? null) : null;
        $ni = $position['next_station_id'] !== null ? ($index[$position['next_station_id']] ?? null) : null;
        if ($li === null || ! $this->onRuns($li, $overlap['runs'])) {
            return null;
        }
        if ($position['at_station'] || $ni === null || $ni === $li) {
            return $ni === null && ! $position['at_station'] ? null : $chain[$li];
        }
        if (! $this->onRuns($ni, $overlap['runs'])) {
            return null;
        }
        $f = $this->fraction($stops[$li]->station, $stops[$ni]->station, $position['latitude'], $position['longitude']);

        return round($chain[$li] + ($chain[$ni] - $chain[$li]) * $f, 1);
    }

    /** @param  list<array{from: int, to: int}>  $runs */
    private function onRuns(int $i, array $runs): bool
    {
        foreach ($runs as $run) {
            if ($i >= min($run['from'], $run['to']) && $i <= max($run['from'], $run['to'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $position
     * @param  array<int, int>  $index
     * @param  list<float>  $chain
     */
    private function uncertainty(array $position, array $index, array $chain): ?float
    {
        if ($position['at_station']) {
            return 0.0;
        }
        $li = $index[$position['last_station_id'] ?? -1] ?? null;
        $ni = $index[$position['next_station_id'] ?? -1] ?? null;

        return $li !== null && $ni !== null ? round(abs($chain[$ni] - $chain[$li]), 1) : null;
    }

    /** Share (0..1) of the way from $a to $b, from straight-line distances to the position. */
    private function fraction(?Station $a, ?Station $b, ?float $lat, ?float $lng): float
    {
        if ($lat === null || $lng === null || ! $a?->hasCoordinates() || ! $b?->hasCoordinates()) {
            return 0.0;
        }
        $fromA = Geo::distanceKm($a->latitude, $a->longitude, $lat, $lng);
        $fromB = Geo::distanceKm($b->latitude, $b->longitude, $lat, $lng);

        return $fromA + $fromB > 0 ? max(0.0, min(1.0, $fromA / ($fromA + $fromB))) : 0.0;
    }

    /**
     * Placed trains first, nearest along the route first; then trains off the shared section; then trains
     * without a position. Provider positions come before timetable projections at the same distance.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function rank(array $items, ?float $selectedKm): array
    {
        $key = function (array $i) use ($selectedKm) {
            $placed = $i['relative_position'] !== 'unknown';
            $km = $i['position']['route_km'] ?? null;

            return [
                $placed ? 0 : ($i['position'] !== null ? 1 : 2),
                $placed && $km !== null && $selectedKm !== null ? abs($km - $selectedKm) : INF,
                ($i['position']['source'] ?? null) === LocationType::Scheduled->value ? 1 : 0,
                -$i['shared_route']['shared_km'],
            ];
        };
        usort($items, fn ($a, $b) => $key($a) <=> $key($b));

        return $items;
    }

    /**
     * @param  array<string, mixed>  $selected
     * @return array<string, mixed>
     */
    private function empty(array $selected, string $status, CarbonImmutable $now, string $message): array
    {
        return [
            'selected_train' => $selected,
            'nearby_trains' => [],
            'meta' => [
                'status' => $status,
                'message' => $message,
                'position_accuracy' => 'none',
                'counts' => [],
                'matching_trains' => 0,
                'candidates_considered' => 0,
                'limit' => 0,
                'thresholds' => null,
                'notes' => [],
                'generated_at' => $now->setTimezone(RailwayClock::timezone())->toIso8601String(),
            ],
        ];
    }

    /** @return array{code: string, name: string}|null */
    private function station(?Station $station): ?array
    {
        return $station ? ['code' => $station->code, 'name' => $station->name] : null;
    }
}
