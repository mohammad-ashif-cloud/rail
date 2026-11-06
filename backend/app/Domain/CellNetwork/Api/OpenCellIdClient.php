<?php

namespace App\Domain\CellNetwork\Api;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * OpenCelliD cell API (https://wiki.opencellid.org/docs/api/overview, checked 2026-11-06). Used by the area
 * collection command and one-off lookups; country-export imports never use it.
 *
 * Contract as documented and observed: GET with the key in the `key` query parameter; JSON only when `format=json` is
 * asked for; some errors come back as HTTP 200 with {"error": "...", "code": n}. getInArea returns at most 50 cells per
 * call (paged with offset; its `count` is the number in that page, the total comes from getInAreaSize) and refuses
 * boxes over 4,000,000 m². Coordinates are rounded (2 decimals for MCC 404-406).
 *
 * The key is never logged or put in a message: results and errors carry the endpoint path only.
 */
class OpenCellIdClient
{
    public const GET = '/cell/get';

    public const AREA = '/cell/getInArea';

    public const AREA_SIZE = '/cell/getInAreaSize';

    /** Query parameters each endpoint documents (besides key and format); anything else is dropped. */
    private const PARAMS = [
        self::GET => ['mcc', 'mnc', 'lac', 'cellid', 'radio'],
        self::AREA => ['BBOX', 'mcc', 'mnc', 'lac', 'radio', 'limit', 'offset'],
        self::AREA_SIZE => ['BBOX', 'mcc', 'mnc', 'lac', 'radio'],
    ];

    /**
     * One request, never throwing for provider answers: the caller inspects the outcome (and records the credit).
     * Throws only when no request may be made (integration disabled, no key, box too large).
     */
    public function call(string $path, array $query): ApiCallResult
    {
        $this->assertCallable();
        if (isset($query['BBOX']) && is_array($query['BBOX'])) {
            $this->assertBoxSize($query['BBOX']);
            $query['BBOX'] = $this->bbox($query['BBOX']);
        }
        $query = array_filter(array_intersect_key($query, array_flip(self::PARAMS[$path])), fn ($v) => $v !== null && $v !== '');

        $started = hrtime(true);
        try {
            $response = Http::baseUrl(rtrim((string) config('opencellid.api.base_url'), '/'))
                ->timeout((int) config('opencellid.api.timeout'))
                ->acceptJson()
                ->get($path, [...$query, 'key' => trim((string) config('opencellid.api.key')), 'format' => 'json']);
        } catch (ConnectionException) {
            return new ApiCallResult('unreachable', null, null, null, $this->ms($started), "OpenCelliD did not answer {$path}.");
        }

        return $this->decode($path, $response, $this->ms($started));
    }

    /** @return array<string, mixed>|null the cell, or null when the API reports "Cell not found" */
    public function cell(int $mcc, int $mnc, int $area, int $cellId, ?string $radio = null): ?array
    {
        $result = $this->call(self::GET, ['mcc' => $mcc, 'mnc' => $mnc, 'lac' => $area, 'cellid' => $cellId, 'radio' => $radio]);

        return $result->outcome === 'not_found' ? null : $this->orThrow($result);
    }

    /**
     * @param  array{min_lat: float, min_lng: float, max_lat: float, max_lng: float}  $box
     * @return array{count: int, cells: list<array<string, mixed>>}
     */
    public function cellsInArea(array $box, array $filters = [], int $limit = 50, int $offset = 0): array
    {
        $body = $this->orThrow($this->call(self::AREA, [...$filters, 'BBOX' => $box,
            'limit' => max(1, min($limit, (int) config('opencellid.api.max_area_results'))), 'offset' => max(0, $offset)]));

        return ['count' => (int) ($body['count'] ?? 0), 'cells' => array_values($body['cells'] ?? [])];
    }

    /** @param  array{min_lat: float, min_lng: float, max_lat: float, max_lng: float}  $box */
    public function countInArea(array $box, array $filters = []): int
    {
        return (int) ($this->orThrow($this->call(self::AREA_SIZE, [...$filters, 'BBOX' => $box]))['count'] ?? 0);
    }

    public function configured(): bool
    {
        return (bool) config('opencellid.enabled') && trim((string) config('opencellid.api.key')) !== '';
    }

    /**
     * Area of a latitude/longitude box in m² on a sphere with the WGS84 equatorial radius:
     * R² · Δλ · (sin φ2 − sin φ1). The equatorial radius over-estimates the ellipsoid's area at Indian latitudes,
     * so a box under the limit here is under it for any reasonable provider calculation.
     */
    public static function boxAreaM2(array $box): float
    {
        $r = 6_378_137.0;

        return abs($r * $r * deg2rad($box['max_lng'] - $box['min_lng']) * (sin(deg2rad($box['max_lat'])) - sin(deg2rad($box['min_lat']))));
    }

    private function decode(string $path, Response $response, int $ms): ApiCallResult
    {
        $body = $response->json();
        $body = is_array($body) ? $body : null;
        $code = isset($body['code']) && isset($body['error']) ? (int) $body['code'] : null;
        $status = $response->status();
        $message = isset($body['error']) ? mb_substr((string) $body['error'], 0, 200) : null;

        $outcome = match (true) {
            $code === 1 => 'not_found',
            $code === 2 || $status === 401 => 'invalid_key',
            $code === 7 || $status === 429 => 'daily_limit',
            $code === 3 || $status === 400 => 'invalid_input',
            $code !== null || $response->failed() || $body === null => 'server_error',
            default => 'ok',
        };

        return new ApiCallResult($outcome, $status, $code, $body, $ms,
            $outcome === 'ok' ? null : "OpenCelliD {$path} failed: ".($message ?? "HTTP {$status}"));
    }

    private function orThrow(ApiCallResult $result): array
    {
        if (! $result->ok()) {
            throw new OpenCellIdException($result->outcome === 'unreachable' ? 'unreachable' : $result->outcome, (string) $result->message);
        }

        return $result->body;
    }

    private function assertCallable(): void
    {
        if (! config('opencellid.enabled')) {
            throw new OpenCellIdException('disabled', 'The OpenCelliD integration is disabled (OPENCELLID_ENABLED=false).');
        }
        if (trim((string) config('opencellid.api.key')) === '') {
            throw new OpenCellIdException('not_configured', 'No OpenCelliD API key is configured (OPENCELLID_API_KEY).');
        }
    }

    private function bbox(array $box): string
    {
        // latmin,lonmin,latmax,lonmax (latitude first), as documented.
        return implode(',', array_map(fn ($v) => rtrim(rtrim(sprintf('%.6F', $v), '0'), '.'),
            [$box['min_lat'], $box['min_lng'], $box['max_lat'], $box['max_lng']]));
    }

    private function assertBoxSize(array $box): void
    {
        if (self::boxAreaM2($box) > (int) config('opencellid.api.max_bbox_m2')) {
            throw new OpenCellIdException('invalid_input', 'The box is larger than the documented 4,000,000 m² API limit.');
        }
    }

    private function ms(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1e6);
    }
}
