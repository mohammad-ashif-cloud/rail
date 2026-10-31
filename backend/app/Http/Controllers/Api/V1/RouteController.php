<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Routes\Services\RouteService;
use App\Domain\Stations\Services\StationService;
use App\Domain\Trains\Services\TrainService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\RoutesBetweenRequest;
use App\Http\Resources\V1\TrainResource;
use App\Http\Resources\V1\TrainStopResource;
use Illuminate\Http\JsonResponse;

class RouteController extends Controller
{
    public function __construct(private readonly RouteService $routes) {}

    public function between(RoutesBetweenRequest $request, StationService $stations): JsonResponse
    {
        $from = $stations->findByCode($request->validated('from')) ?? abort(404, 'Origin station was not found.');
        $to = $stations->findByCode($request->validated('to')) ?? abort(404, 'Destination station was not found.');

        $trains = $this->routes->between($from, $to);

        return response()->json([
            'data' => $trains,
            'meta' => [
                'from' => ['code' => $from->code, 'name' => $from->name],
                'to' => ['code' => $to->code, 'name' => $to->name],
                'count' => $trains->count(),
                'notice' => 'Scheduled services from the open dataset. Running days are not verified.',
            ],
        ])->header('Cache-Control', 'public, max-age=300');
    }

    /**
     * A route is identified by the train number that operates it.
     */
    public function show(string $id, TrainService $trains): JsonResponse
    {
        $train = $trains->withRoute($trains->findByNumber($id) ?? abort(404, "Route {$id} was not found."));

        return response()->json([
            'data' => [
                'id' => $train->train_number,
                'train' => new TrainResource((clone $train)->unsetRelation('stops')),
                'stops' => TrainStopResource::collection($train->stops),
                'geometry' => $this->routes->geometry($train),
            ],
        ])->header('Cache-Control', 'public, max-age=300');
    }
}
