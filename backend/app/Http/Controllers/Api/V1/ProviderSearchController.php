<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Providers\RailRadar\ProviderSearchService;
use App\Http\Controllers\Api\V1\Concerns\RespondsWithProviderData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ProviderSearchRequest;
use Illuminate\Http\JsonResponse;

/** Autocomplete against RailRadar's current train and station lists. */
class ProviderSearchController extends Controller
{
    use RespondsWithProviderData;

    public function __invoke(ProviderSearchRequest $request, ProviderSearchService $search): JsonResponse
    {
        $q = $request->validated('q');
        $limit = (int) ($request->validated('limit') ?? 10);
        $payload = $request->validated('kind') === 'trains' ? $search->trains($q, $limit) : $search->stations($q, $limit);

        return $this->provider($payload, 3600);
    }
}
