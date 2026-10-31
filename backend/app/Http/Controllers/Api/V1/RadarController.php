<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Tracking\Services\RadarService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\RadarTrainsRequest;
use Illuminate\Http\JsonResponse;

class RadarController extends Controller
{
    public function __construct(private readonly RadarService $radar) {}

    public function overview(): JsonResponse
    {
        return response()->json(['data' => $this->radar->overview()])
            ->header('Cache-Control', 'public, max-age=30');
    }

    public function trains(RadarTrainsRequest $request): JsonResponse
    {
        return response()->json($this->radar->trains($request->validated()))
            ->header('Cache-Control', 'public, max-age=15');
    }

    public function network(): JsonResponse
    {
        return response()->json(['data' => $this->radar->network()])
            ->header('Cache-Control', 'public, max-age=3600');
    }
}
