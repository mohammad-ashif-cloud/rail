<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CellNetwork\Models\CellLocation;
use App\Domain\CellNetwork\Regions\RegionRegistry;
use App\Domain\CellNetwork\Regions\RouteCorridor;
use App\Domain\CellNetwork\Services\CellCache;
use App\Domain\CellNetwork\Services\CellDataQualityService;
use App\Domain\CellNetwork\Services\CellLocationQuery;
use App\Domain\CellNetwork\Services\CellPresenter;
use App\Domain\Trains\Models\Train;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CellLocationsRequest;
use App\Http\Requests\Api\V1\NearbyCellsRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Stored cell locations (docs/opencellid-api.md). Only imported records are returned; every response carries the
 * licence attribution and a notice that these are estimated cell positions, not live connections.
 */
class CellLocationController extends Controller
{
    public function __construct(
        private readonly CellLocationQuery $query,
        private readonly CellPresenter $presenter,
        private readonly CellCache $cache,
        private readonly RegionRegistry $regions,
    ) {}

    public function index(CellLocationsRequest $request): JsonResponse
    {
        $f = $request->validated();
        $body = $this->cache->remember('index', $f, function () use ($f) {
            $corridor = null;
            if (isset($f['train'])) {
                $train = Train::query()->where('train_number', strtoupper($f['train']))->first() ?? abort(404, "Train {$f['train']} was not found.");
                $corridor = RouteCorridor::forTrain($train, (float) $f['corridor_km']);
                if ($corridor === null) {
                    return ['data' => [], 'meta' => $this->presenter->meta(['count' => 0, 'truncated' => false, 'corridor_km' => (float) $f['corridor_km'],
                        'corridor_note' => 'This train has too few stations with coordinates to draw its route.'])];
                }
            }
            $result = $this->query->search($f, $corridor);

            return [
                'data' => $result['cells']->map(fn ($c) => $this->presenter->cell($c))->all(),
                'meta' => $this->presenter->meta(array_filter([
                    'region' => $f['region'] ?? null,
                    'count' => $result['cells']->count(),
                    'truncated' => $result['truncated'],
                    'limit' => (int) ($f['limit'] ?? config('opencellid.api_limits.max_index_results')),
                    'corridor_km' => $corridor?->widthKm,
                ], fn ($v) => $v !== null)),
            ];
        });

        return $this->json($body);
    }

    public function nearby(NearbyCellsRequest $request): JsonResponse
    {
        $f = $request->validated();
        $radius = (float) ($f['radius_km'] ?? 2);
        $body = $this->cache->remember('nearby', $f, function () use ($f, $radius) {
            $rows = $this->query->nearby((float) $f['latitude'], (float) $f['longitude'], $radius, $f);

            return [
                'data' => $rows->map(fn ($r) => $this->presenter->cell($r['cell'], $r['distance_km']))->all(),
                'meta' => $this->presenter->meta(array_filter([
                    'region' => $f['region'] ?? null,
                    'count' => $rows->count(),
                    'radius_km' => $radius,
                    'centre' => ['latitude' => (float) $f['latitude'], 'longitude' => (float) $f['longitude']],
                    'distance_note' => 'Distance to the estimated cell location, not to a mast.',
                ], fn ($v) => $v !== null)),
            ];
        });

        return $this->json($body);
    }

    public function show(int $id): JsonResponse
    {
        $cell = CellLocation::query()->where('source', config('opencellid.source'))->findOrFail($id);

        return $this->json(['data' => $this->presenter->cell($cell), 'meta' => $this->presenter->meta()]);
    }

    public function statistics(Request $request, CellDataQualityService $quality): JsonResponse
    {
        $region = $this->region($request);

        return $this->json($this->cache->remember('statistics', ['region' => $region->code], fn () => [
            'data' => $quality->statistics($region),
            'meta' => $this->presenter->meta(['region' => $region->code, 'quality_note' => 'Quality labels are RailVerse classifications, not OpenCelliD scores.']),
        ]));
    }

    public function operators(Request $request, CellDataQualityService $quality): JsonResponse
    {
        $region = $this->region($request);

        return $this->json($this->cache->remember('operators', ['region' => $region->code], fn () => [
            'data' => $quality->operators($region),
            'meta' => $this->presenter->meta(['region' => $region->code,
                'operator_note' => 'Operator names appear only where a verified MCC/MNC mapping is configured; otherwise use MCC/MNC.']),
        ]));
    }

    public function technologies(Request $request, CellDataQualityService $quality): JsonResponse
    {
        $region = $this->region($request);

        return $this->json($this->cache->remember('technologies', ['region' => $region->code], fn () => [
            'data' => $quality->technologies($region),
            'meta' => $this->presenter->meta(['region' => $region->code]),
        ]));
    }

    /** Configured regions (for the region filter). */
    public function regions(): JsonResponse
    {
        return $this->json([
            'data' => collect($this->regions->codes())->map(fn ($code) => $this->regions->get($code)->toArray())->all(),
            'meta' => $this->presenter->meta(['default_region' => config('opencellid.default_region')]),
        ]);
    }

    public function coverage(Request $request, CellDataQualityService $quality): JsonResponse
    {
        $region = $this->region($request);

        return $this->json($this->cache->remember('coverage', ['region' => $region->code], fn () => [
            'data' => $quality->coverage($region),
            'meta' => $this->presenter->meta(['region' => $region->code]),
        ]));
    }

    private function region(Request $request)
    {
        $request->validate(['region' => ['nullable', 'string', Rule::in($this->regions->codes())]]);

        return $request->filled('region') ? $this->regions->get($request->string('region')) : $this->regions->default();
    }

    private function json(array $body): JsonResponse
    {
        $a = config('opencellid.attribution');

        // The credit also travels as a header, for clients that drop the body's meta.
        return response()->json($body)
            ->header('Cache-Control', 'public, max-age=300')
            ->header('Link', "<{$a['source_url']}>; rel=\"via\", <{$a['licence_url']}>; rel=\"license\"");
    }
}
