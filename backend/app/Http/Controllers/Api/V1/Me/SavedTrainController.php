<?php

namespace App\Http\Controllers\Api\V1\Me;

use App\Domain\Alerts\Models\SavedTrain;
use App\Domain\Trains\Models\Train;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreSavedTrainRequest;
use App\Http\Resources\V1\SavedTrainResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class SavedTrainController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $saved = SavedTrain::query()
            ->where('user_id', $request->user()->id)
            ->with('train.sourceStation', 'train.destinationStation')
            ->latest()
            ->paginate(50);

        return SavedTrainResource::collection($saved);
    }

    public function store(StoreSavedTrainRequest $request): JsonResponse
    {
        $train = Train::query()->where('train_number', $request->validated('train_number'))->firstOrFail();

        $saved = SavedTrain::query()->firstOrCreate(
            ['user_id' => $request->user()->id, 'train_id' => $train->id],
            ['label' => $request->validated('label')],
        );

        return (new SavedTrainResource($saved->load('train.sourceStation', 'train.destinationStation')))
            ->response()
            ->setStatusCode($saved->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(Request $request, string $number): JsonResponse
    {
        SavedTrain::query()
            ->where('user_id', $request->user()->id)
            ->whereHas('train', fn ($q) => $q->where('train_number', $number))
            ->delete();

        return response()->json(null, 204);
    }
}
