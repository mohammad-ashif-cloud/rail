<?php

namespace App\Domain\Providers\Adapters;

use App\Domain\Providers\Contracts\RailwayDataProvider;
use App\Domain\Providers\Data\ProviderLiveStatus;
use App\Domain\Providers\Exceptions\ProviderException;
use App\Domain\Railway\Enums\LocationType;
use App\Domain\Railway\Enums\RunningStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Adapter for the RailRadar API (https://railradar.in/docs).
 *
 * Disabled unless RAILRADAR_ENABLED=true and RAILRADAR_API_KEY is set.
 *
 * Mapping verified against real responses on 2026-11-01 (Developer plan): base URL https://api.railradar.in/v1,
 * Bearer auth, GET /trains/{number}/live?date=Y-m-d, envelope { success, data, meta: { timestamp, source } }.
 * Relevant fields: data.status (`not-started`, `running`, …), data.trackingMode (`none`, `real-time`),
 * data.delayMinutes, data.lastUpdatedAt, data.currentLocation { stationCode, sequence, status (`at-station`,
 * `departed`), distanceFromOriginKm, speedKmh? }, data.route[] { sequence, stationCode, distance, provenance? }.
 *
 * Classification:
 *  - The API returns no coordinates, not even on paid plans. Positions are therefore never `reported`;
 *    JourneyRecorder estimates them from the reported station or delay.
 *  - With trackingMode `none` (or a train that has not started) the response is a timetable prediction,
 *    so nothing is returned except a cancellation. Route stops with provenance `predicted` are forecasts.
 */
class RailRadarProvider implements RailwayDataProvider
{
    /** Back-off when the monthly quota is used up; renewal is manual, so check again a few times a day. */
    private const QUOTA_EXHAUSTED_BACKOFF_SECONDS = 21600;

    /** Route points either side of the current one passed on for position estimates. */
    private const ROUTE_WINDOW = 8;

    public function key(): string
    {
        return 'railradar';
    }

    public function displayName(): string
    {
        return 'RailRadar API';
    }

    public function isConfigured(): bool
    {
        return (bool) config('railverse.providers.railradar.enabled')
            && filled(config('railverse.providers.railradar.api_key'));
    }

    public function isDemo(): bool
    {
        return false;
    }

    public function capabilities(): array
    {
        return ['live_status'];
    }

    public function sourceNote(): ?string
    {
        return 'Live data from RailRadar, which combines crowdsourced and official running information. It may lag or contain errors.';
    }

    public function liveStatus(string $trainNumber, CarbonImmutable $journeyDate): ?ProviderLiveStatus
    {
        $config = config('railverse.providers.railradar');

        try {
            $response = Http::baseUrl($config['base_url'])
                ->withToken($config['api_key'])
                ->acceptJson()
                ->timeout($config['timeout'])
                ->get('/trains/'.rawurlencode($trainNumber).'/live', [
                    'date' => $journeyDate->format('Y-m-d'),
                ]);
        } catch (ConnectionException $e) {
            throw new ProviderException('Connection to RailRadar failed');
        }

        if ($response->status() === 404) {
            return null;
        }

        if ($response->status() === 429) {
            throw $this->rateLimited($response);
        }

        if (! $response->successful()) {
            throw new ProviderException('RailRadar responded with HTTP '.$response->status(), $response->status());
        }

        $body = $response->json();

        return $this->map($body, $trainNumber, $journeyDate, $response->status());
    }

    /**
     * @param  mixed  $body  decoded JSON
     */
    public function map(mixed $body, string $trainNumber, CarbonImmutable $journeyDate, int $status = 200): ?ProviderLiveStatus
    {
        if (! is_array($body) || ! array_key_exists('success', $body)) {
            throw ProviderException::invalidResponse('missing envelope', $status);
        }

        if ($body['success'] !== true) {
            throw ProviderException::invalidResponse('success=false', $status);
        }

        $data = $body['data'] ?? null;
        if (! is_array($data) || empty($data)) {
            return null;
        }

        if (isset($data['trainNumber']) && (string) $data['trainNumber'] !== $trainNumber) {
            throw ProviderException::invalidResponse('train number mismatch', $status);
        }

        $reportedAt = $this->parseTime($data['lastUpdatedAt'] ?? null) ?? $this->parseTime($body['meta']['timestamp'] ?? null);
        if ($reportedAt === null) {
            throw ProviderException::invalidResponse('no timestamp', $status);
        }

        $runningStatus = $this->mapStatus($data['status'] ?? null);
        $statusText = is_string($data['status'] ?? null) ? mb_substr($data['status'], 0, 255) : null;

        if (! $this->isObserved($data, $runningStatus)) {
            // A timetable prediction, not an observation. Only a cancellation is worth passing on.
            return $runningStatus === RunningStatus::Cancelled
                ? new ProviderLiveStatus(
                    trainNumber: $trainNumber,
                    journeyDate: $journeyDate->format('Y-m-d'),
                    reportedAt: $reportedAt,
                    runningStatus: $runningStatus,
                    locationType: LocationType::Unknown,
                    statusText: $statusText,
                )
                : null;
        }

        $current = is_array($data['currentLocation'] ?? null) ? $data['currentLocation'] : [];
        $atStation = ($current['status'] ?? null) === 'at-station';
        if ($runningStatus === RunningStatus::Running && $atStation) {
            $runningStatus = RunningStatus::AtStation;
        }

        $delay = $data['delayMinutes'] ?? $current['delayMinutes'] ?? null;
        $speed = $current['speedKmh'] ?? $data['speedKmh'] ?? null;

        return new ProviderLiveStatus(
            trainNumber: $trainNumber,
            journeyDate: $journeyDate->format('Y-m-d'),
            reportedAt: $reportedAt,
            runningStatus: $runningStatus,
            // The observation (station, delay) is reported; the API has no coordinates.
            locationType: LocationType::Reported,
            delayMinutes: is_numeric($delay) ? (int) $delay : null,
            speedKmh: is_numeric($speed) ? (int) $speed : null,
            lastStationCode: $this->code($current['stationCode'] ?? null),
            nextStationCode: $this->code($data['nextHalt']['stationCode'] ?? null),
            statusText: $statusText,
            distanceKm: $atStation ? null : $this->number($current['distanceFromOriginKm'] ?? null),
            routeKm: $atStation ? [] : $this->routeAround($data['route'] ?? null, $current['sequence'] ?? null),
            nextScheduledArrival: $this->scheduledArrival($data['route'] ?? null, $data['nextHalt'] ?? null),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function isObserved(array $data, RunningStatus $status): bool
    {
        $mode = is_string($data['trackingMode'] ?? null) ? strtolower($data['trackingMode']) : '';

        return $mode !== '' && $mode !== 'none'
            && ! in_array($status, [RunningStatus::NotStarted, RunningStatus::Cancelled, RunningStatus::Unknown], true);
    }

    /**
     * Route points near the current one with their distance from the origin. A window rather than the two
     * neighbours, because stations opened or renamed after 2016 are missing from our reference data.
     *
     * @return list<array{code: string, km: float}>
     */
    private function routeAround(mixed $route, mixed $sequence): array
    {
        if (! is_array($route) || ! is_numeric($sequence)) {
            return [];
        }

        $points = [];
        foreach ($route as $stop) {
            $seq = is_array($stop) ? ($stop['sequence'] ?? null) : null;
            if (! is_int($seq) || abs($seq - (int) $sequence) > self::ROUTE_WINDOW) {
                continue;
            }
            $code = $this->code($stop['stationCode'] ?? null);
            $km = $this->number($stop['distance'] ?? null);
            if ($code !== null && $km !== null) {
                $points[$seq] = ['code' => $code, 'km' => $km];
            }
        }
        ksort($points);

        return array_values($points);
    }

    /**
     * Timetabled (not predicted) arrival at the next halt, from RailRadar's current timetable.
     */
    private function scheduledArrival(mixed $route, mixed $nextHalt): ?CarbonImmutable
    {
        if (! is_array($route) || ! is_array($nextHalt) || ! is_int($nextHalt['sequence'] ?? null)) {
            return null;
        }
        foreach ($route as $stop) {
            if (is_array($stop) && ($stop['sequence'] ?? null) === $nextHalt['sequence']
                && $this->code($stop['stationCode'] ?? null) === $this->code($nextHalt['stationCode'] ?? null)) {
                return $this->parseTime($stop['scheduledArrival'] ?? null);
            }
        }

        return null;
    }

    private function rateLimited(Response $response): ProviderException
    {
        if ($response->header('x-ratelimit-remaining-month') === '0') {
            return new ProviderException('RailRadar monthly quota exhausted', 429, self::QUOTA_EXHAUSTED_BACKOFF_SECONDS);
        }

        $retryAfter = $response->header('Retry-After');

        return new ProviderException(
            'RailRadar rate limit reached',
            429,
            is_numeric($retryAfter) ? max(1, min((int) $retryAfter, 3600)) : 60,
        );
    }

    private function mapStatus(mixed $status): RunningStatus
    {
        $s = is_string($status) ? str_replace(['-', '_'], ' ', strtolower($status)) : '';

        return match (true) {
            str_contains($s, 'cancel') => RunningStatus::Cancelled,
            str_contains($s, 'not started'), str_contains($s, 'yet to start') => RunningStatus::NotStarted,
            str_contains($s, 'reached destination'), str_contains($s, 'completed') => RunningStatus::Completed,
            str_contains($s, 'arrived'), str_contains($s, 'at station') => RunningStatus::AtStation,
            str_contains($s, 'running'), str_contains($s, 'departed') => RunningStatus::Running,
            default => RunningStatus::Unknown,
        };
    }

    private function parseTime(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }
    }

    private function number(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    private function code(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[A-Z0-9]{1,8}$/', strtoupper($value)) ? strtoupper($value) : null;
    }
}
