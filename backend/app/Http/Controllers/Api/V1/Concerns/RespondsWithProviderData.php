<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use Illuminate\Http\JsonResponse;

trait RespondsWithProviderData
{
    /**
     * Provider-backed payloads always answer 200 with meta.status saying whether data is present,
     * so a provider outage never looks like a missing train or station.
     *
     * @param  array{data: mixed, meta: array<string, mixed>}  $payload
     * @param  int  $maxAge  browser/CDN cache for successful answers; 0 = never cache (personal or fast-changing data)
     */
    private function provider(array $payload, int $maxAge): JsonResponse
    {
        $cache = $maxAge > 0 && $payload['meta']['status'] === 'ok' ? "public, max-age={$maxAge}" : 'no-store';

        return response()->json($payload)->header('Cache-Control', $cache);
    }
}
