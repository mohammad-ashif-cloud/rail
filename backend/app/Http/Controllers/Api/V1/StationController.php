<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Railway\Support\RailwayClock;
use App\Domain\Stations\Models\Station;
use App\Domain\Stations\Services\StationLiveBoardService;
use App\Domain\Stations\Services\StationService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\SearchRequest;
use App\Http\Requests\Api\V1\StationBoardRequest;
use App\Http\Resources\V1\StationResource;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class StationController extends Controller
{
    public function __construct(private readonly StationService $stations) {}

    public function search(SearchRequest $request): AnonymousResourceCollection
    {
        return StationResource::collection($this->stations->search($request->validated()));
    }

    public function show(string $code): JsonResponse
    {
        $station = $this->find($code)->loadCount(['stops' => fn ($q) => $q->halting()]);

        return (new StationResource($station))->response()->header('Cache-Control', 'public, max-age=300');
    }

    /**
     * Station board: the scheduled timetable for the window from the open dataset, plus RailRadar's live
     * board (expected times and delays as reported) when the provider is available. Each part says its source.
     */
    public function live(string $code, StationBoardRequest $request, StationLiveBoardService $boards): JsonResponse
    {
        $station = $this->find($code);
        $from = $request->validated('from')
            ? CarbonImmutable::createFromFormat('H:i', $request->validated('from'), RailwayClock::timezone())
            : null;
        $hours = (int) ($request->validated('hours') ?? 4);
        $board = $this->stations->timetableBoard($station, $from, $hours);
        // The provider window is always now - 4 h .. now + hours, in steps of 2/4/6/8; a custom start time has no live view.
        $live = $from === null ? $boards->board($station->code, min(8, max(2, (int) ceil($hours / 2) * 2))) : null;
        $liveOk = $live !== null && $live['meta']['status'] === 'ok';

        return response()->json([
            'data' => [
                'station' => ['code' => $station->code, 'name' => $station->name],
                'window' => $board['window'],
                'timezone' => RailwayClock::timezone(),
                'live' => $liveOk ? $live['data'] : null,
                'scheduled' => $board['departures'],
            ],
            'meta' => [
                'live_available' => $liveOk,
                'live' => $live['meta'] ?? null,
                'notice' => $liveOk
                    ? 'Live board from RailRadar; the scheduled list below is from the open dataset (about 2016) and its running days are not verified.'
                    : 'Live arrivals and departures are unavailable right now. Showing scheduled timetable data from the open dataset. Running days are not verified.',
                'source' => config('railverse.dataset.name'),
            ],
        ])->header('Cache-Control', $liveOk ? 'public, max-age=60' : 'public, max-age=30');
    }

    private function find(string $code): Station
    {
        return $this->stations->findByCode($code) ?? abort(404, 'Station '.strtoupper($code).' was not found.');
    }
}
