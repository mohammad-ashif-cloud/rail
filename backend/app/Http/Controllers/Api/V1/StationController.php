<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Railway\Support\RailwayClock;
use App\Domain\Stations\Models\Station;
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
     * Station board. No licensed live station-board provider is configured, so this returns the
     * scheduled timetable for the window and states that live arrivals are unavailable.
     */
    public function live(string $code, StationBoardRequest $request): JsonResponse
    {
        $station = $this->find($code);
        $from = $request->validated('from')
            ? CarbonImmutable::createFromFormat('H:i', $request->validated('from'), RailwayClock::timezone())
            : null;
        $board = $this->stations->timetableBoard($station, $from, (int) ($request->validated('hours') ?? 4));

        return response()->json([
            'data' => [
                'station' => ['code' => $station->code, 'name' => $station->name],
                'window' => $board['window'],
                'timezone' => RailwayClock::timezone(),
                'live' => null,
                'scheduled' => $board['departures'],
            ],
            'meta' => [
                'live_available' => false,
                'notice' => 'Live arrivals and departures need a licensed provider, and none is configured. Showing scheduled timetable data from the open dataset. Running days are not verified.',
                'source' => config('railverse.dataset.name'),
            ],
        ])->header('Cache-Control', 'public, max-age=60');
    }

    private function find(string $code): Station
    {
        return $this->stations->findByCode($code) ?? abort(404, 'Station '.strtoupper($code).' was not found.');
    }
}
