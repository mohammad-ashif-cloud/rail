<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Routes\Services\RouteService;
use App\Domain\Tracking\Services\LiveStatusService;
use App\Domain\Trains\Models\Train;
use App\Domain\Trains\Services\TrainService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\JourneyDateRequest;
use App\Http\Requests\Api\V1\SearchRequest;
use App\Http\Resources\V1\TrainResource;
use App\Http\Resources\V1\TrainStopResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Cache;

class TrainController extends Controller
{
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
        $train = $this->find($number);

        return (new TrainResource($train))->response()->header('Cache-Control', 'public, max-age=300');
    }

    public function route(string $number, RouteService $routes): JsonResponse
    {
        $train = $this->trains->withRoute($this->find($number));

        return response()->json([
            'data' => [
                'train' => new TrainResource((clone $train)->unsetRelation('stops')),
                'stops' => TrainStopResource::collection($train->stops),
                'geometry' => $routes->geometry($train),
            ],
            'meta' => ['source' => $train->data_source],
        ])->header('Cache-Control', 'public, max-age=300');
    }

    public function live(string $number, JourneyDateRequest $request, LiveStatusService $live): JsonResponse
    {
        $train = $this->trains->withRoute($this->find($number));

        return response()->json(['data' => $live->forTrain($train, $request->journeyDate())])
            ->header('Cache-Control', 'no-store');
    }

    private function find(string $number): Train
    {
        return $this->trains->findByNumber($number) ?? abort(404, "Train {$number} was not found.");
    }
}
