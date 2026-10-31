<?php

namespace App\Http\Controllers\Api\V1\Me;

use App\Domain\Alerts\Models\Alert;
use App\Domain\Stations\Models\Station;
use App\Domain\Trains\Models\Train;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreAlertRequest;
use App\Http\Resources\V1\AlertResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AlertController extends Controller
{
    private const MAX_ALERTS_PER_USER = 50;

    public function index(Request $request): AnonymousResourceCollection
    {
        return AlertResource::collection(
            Alert::query()->where('user_id', $request->user()->id)->with('train', 'station')->latest()->get()
        );
    }

    public function store(StoreAlertRequest $request): JsonResponse
    {
        $userId = $request->user()->id;
        if (Alert::query()->where('user_id', $userId)->count() >= self::MAX_ALERTS_PER_USER) {
            abort(422, 'Alert limit reached ('.self::MAX_ALERTS_PER_USER.'). Remove an alert first.');
        }

        $alert = Alert::create([
            'user_id' => $userId,
            'train_id' => Train::query()->where('train_number', $request->validated('train_number'))->value('id'),
            'station_id' => $request->validated('station_code')
                ? Station::query()->where('code', $request->validated('station_code'))->value('id')
                : null,
            'alert_type' => $request->validated('alert_type'),
            'threshold_minutes' => $request->validated('threshold_minutes'),
            'is_active' => true,
        ]);

        return (new AlertResource($alert->load('train', 'station')))->response()->setStatusCode(201);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $deleted = Alert::query()->where('user_id', $request->user()->id)->whereKey($id)->delete();

        return $deleted ? response()->json(null, 204) : abort(404, 'Alert not found.');
    }

    public function notifications(Request $request): JsonResponse
    {
        $items = $request->user()->notifications()->latest()->limit(50)->get()->map(fn ($n) => [
            'id' => $n->id,
            'data' => $n->data,
            'read_at' => $n->read_at?->toIso8601String(),
            'created_at' => $n->created_at?->toIso8601String(),
        ]);

        return response()->json(['data' => $items]);
    }
}
