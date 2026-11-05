<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Crowd\Services\CellTowerService;
use App\Domain\Crowd\Services\CrowdSampleService;
use App\Domain\Railway\Support\RailwayClock;
use App\Domain\Routes\Services\RouteService;
use App\Domain\Tracking\Services\DisruptionService;
use App\Domain\Tracking\Services\LiveStatusService;
use App\Domain\Tracking\Services\NearbyTrainsService;
use App\Domain\Trains\Models\Train;
use App\Domain\Trains\Services\CurrentTimetableService;
use App\Domain\Trains\Services\TrainInsightsService;
use App\Domain\Trains\Services\TrainService;
use App\Http\Controllers\Api\V1\Concerns\RespondsWithProviderData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\JourneyDateRequest;
use App\Http\Requests\Api\V1\NearbyTrainsRequest;
use App\Http\Requests\Api\V1\SearchRequest;
use App\Http\Requests\Api\V1\StoreCrowdSampleRequest;
use App\Http\Requests\Api\V1\TravelQueryRequest;
use App\Http\Resources\V1\TrainResource;
use App\Http\Resources\V1\TrainStopResource;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Cache;

class TrainController extends Controller
{
    use RespondsWithProviderData;

    public function __construct(private readonly TrainService $trains) {}

    public function search(SearchRequest $request): AnonymousResourceCollection
    {
        return TrainResource::collection($this->trains->search($request->validated()));
    }

    public function types(): JsonResponse
    {
        $types = Cache::remember('trains:types', 3600, fn () => $this->trains->types());

        return response()->json(['data' => $types])->header('Cache-Control', 'public, max-age=3600');
    }

    public function show(string $number): JsonResponse
    {
        // Details follow the current timetable when available (see CurrentTimetableService).
        $train = $this->trains->withCurrentRoute($this->find($number));

        return (new TrainResource((clone $train)->unsetRelation('stops')))->response()->header('Cache-Control', 'public, max-age=300');
    }

    public function route(string $number, RouteService $routes): JsonResponse
    {
        $train = $this->trains->withCurrentRoute($this->find($number));

        return response()->json([
            'data' => [
                'train' => new TrainResource((clone $train)->unsetRelation('stops')),
                'stops' => TrainStopResource::collection($train->stops),
                'geometry' => $routes->geometry($train),
                'timetable' => $this->timetable($train),
            ],
            'meta' => ['source' => $train->data_source],
        ])->header('Cache-Control', 'public, max-age=300');
    }

    public function live(string $number, JourneyDateRequest $request, LiveStatusService $live): JsonResponse
    {
        $train = $this->trains->withCurrentRoute($this->find($number));

        return response()->json(['data' => $live->forTrain($train, $request->journeyDate())])
            ->header('Cache-Control', 'no-store');
    }

    /**
     * A GPS fix a passenger chose to share (opt-in, anonymous; docs/crowd-positions.md). 202 either way: the answer
     * says whether it was used, so the phone can tell its user why not (e.g. "you are not on this train's route").
     */
    public function crowdSample(string $number, StoreCrowdSampleRequest $request, CrowdSampleService $crowd): JsonResponse
    {
        $result = $crowd->ingest($this->find($number), RailwayClock::journeyDate($request->validated('date')), [
            'token' => $request->validated('token'),
            'latitude' => (float) $request->validated('latitude'),
            'longitude' => (float) $request->validated('longitude'),
            'accuracy_m' => (float) $request->validated('accuracy'),
            'speed_mps' => $request->validated('speed') !== null ? (float) $request->validated('speed') : null,
            'recorded_at' => CarbonImmutable::createFromTimestampMsUTC((int) $request->validated('recorded_at')),
            'simulated' => (bool) ($request->validated('simulated') ?? false),
            'cells' => $request->cells(),
        ]);

        return response()->json(['data' => $result], 202)->header('Cache-Control', 'no-store');
    }

    /**
     * Mobile network cells learned along this train's route (from passengers' shared points; docs/crowd-positions.md),
     * saved with an offline journey so the app can estimate an approximate position when GPS has no fix.
     */
    public function cells(string $number, CellTowerService $cells): JsonResponse
    {
        $train = $this->trains->withCurrentRoute($this->find($number));
        $data = Cache::remember("cells:route:{$train->train_number}", 3600, fn () => $cells->alongRoute($train));

        return response()->json(['data' => $data, 'meta' => ['count' => count($data)]])->header('Cache-Control', 'public, max-age=3600');
    }

    /**
     * Other trains on this train's route now (ahead, behind, opposite direction), for a journey in progress.
     * Uses stored observations and timetable projections: no provider request per candidate.
     */
    public function nearby(string $number, NearbyTrainsRequest $request, NearbyTrainsService $nearby): JsonResponse
    {
        $train = $this->find($number);
        $date = $request->journeyDate();
        $limit = (int) ($request->validated('limit') ?? 20);
        $direction = $request->validated('direction') ?? 'all';
        $key = sprintf('nearby:response:%s:%s:%d:%s', $train->train_number, $date->format('Y-m-d'), $limit, $direction);
        $payload = Cache::remember($key, (int) config('railverse.nearby.response_cache_seconds'),
            fn () => $nearby->forTrain($this->trains->withCurrentRoute($train), $date, $limit, $direction));

        return response()->json($payload)->header('Cache-Control', 'no-store');
    }

    /** Current timetable from the provider: running days, classes, timings, platforms. */
    public function schedule(string $number, TrainInsightsService $insights): JsonResponse
    {
        return $this->provider($insights->schedule($this->find($number)->train_number), 3600);
    }

    /** Railway track geometry for the route, from the provider. */
    public function track(string $number, TrainInsightsService $insights): JsonResponse
    {
        return $this->provider($insights->track($this->find($number)->train_number), 86400);
    }

    public function punctuality(string $number, TrainInsightsService $insights): JsonResponse
    {
        return $this->provider($insights->punctuality($this->find($number)->train_number), 3600);
    }

    public function coaches(string $number, Request $request, TrainInsightsService $insights): JsonResponse
    {
        $station = $request->validate(['station' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{1,8}$/']])['station'] ?? null;

        return $this->provider($insights->coaches($this->find($number)->train_number, $station ? strtoupper($station) : null), 3600);
    }

    public function seats(string $number, TravelQueryRequest $request, TrainInsightsService $insights): JsonResponse
    {
        return $this->provider($insights->seats($this->find($number)->train_number, $request->providerQuery()), 0);
    }

    public function fare(string $number, TravelQueryRequest $request, TrainInsightsService $insights): JsonResponse
    {
        return $this->provider($insights->fare($this->find($number)->train_number, $request->providerQuery()), 600);
    }

    /** Active cancellations, diversions and reschedules for this train. */
    public function disruptions(string $number, DisruptionService $disruptions): JsonResponse
    {
        return $this->provider($disruptions->forTrain($this->find($number)->train_number), 120);
    }

    /**
     * Which timetable the stops and times come from.
     *
     * @return array{source: string, label: string, fetched_at: ?string}
     */
    private function timetable(Train $train): array
    {
        $current = $train->getAttribute('timetable_source') === CurrentTimetableService::PROVIDER;

        return [
            'source' => $current ? CurrentTimetableService::PROVIDER : CurrentTimetableService::DATASET,
            'label' => $current ? 'Current timetable' : 'Open dataset timetable (about 2016)',
            'fetched_at' => $train->getAttribute('timetable_fetched_at'),
        ];
    }

    private function find(string $number): Train
    {
        return $this->trains->findByNumber($number) ?? abort(404, "Train {$number} was not found.");
    }
}
