<?php

namespace App\Domain\Providers\Adapters;

use App\Domain\Providers\Contracts\RailwayDataProvider;
use App\Domain\Providers\Data\ProviderLiveStatus;
use App\Domain\Providers\Exceptions\ProviderException;
use App\Domain\Providers\RailRadar\RailRadarTransport;
use App\Domain\Railway\Enums\LocationType;
use App\Domain\Railway\Enums\RunningStatus;
use Carbon\CarbonImmutable;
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
 * `departed`), distanceFromOriginKm, speedKmh? }, data.route[] { sequence, stationCode, distance, status, scheduled*,
 * actualArrival?, actualDeparture?, delayArrival?, delayDeparture?, provenance? }.
 *
 * Classification:
 *  - The API returns no coordinates, not even on paid plans. Positions are therefore never `reported`;
 *    JourneyRecorder estimates them from the reported station or delay.
 *  - With trackingMode `none` (or a train that has not started) the response is a timetable prediction,
 *    so nothing is returned except a cancellation. Route stops with provenance `predicted` are forecasts.
 *  - Station events: actual times are only taken from route stops the train has reached (status `arrived` or
 *    `departed`) that are not `predicted`. ProviderLiveStatus also drops any "actual" time later than the report.
 */
class RailRadarProvider implements RailwayDataProvider
{
    /** Route stop statuses meaning the train has been there. */
    private const REACHED = ['arrived', 'departed'];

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

    public function __construct(private readonly RailRadarTransport $transport) {}

    public function isConfigured(): bool
    {
        return $this->transport->isConfigured();
    }

    public function isDemo(): bool
    {
        return false;
    }

    public function capabilities(): array
    {
        // api = the wider RailRadar API used through RailRadarClient (schedules, boards, geometry, ...).
        return ['live_status', 'api'];
    }

    public function sourceNote(): ?string
    {
        return 'Live running data that combines crowdsourced and official running information. It may lag or contain errors.';
    }

    public function liveStatus(string $trainNumber, CarbonImmutable $journeyDate): ?ProviderLiveStatus
    {
        $response = $this->transport->send('GET', '/trains/'.rawurlencode($trainNumber).'/live', [
            'date' => $journeyDate->format('Y-m-d'),
        ]);

        return $response['found'] ? $this->map($response['body'], $trainNumber, $journeyDate) : null;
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
            stationEvents: $this->stationEvents($data['route'] ?? null, $current['sequence'] ?? null),
        );
    }

    /**
     * Actual arrival/departure times at stops already reached, and at the stop the train is at now when the provider
     * marks its times as observed (its status there is not arrived/departed while the train stands at the platform).
     * Forecasts (provenance `predicted`) are skipped.
     *
     * @return list<array<string, mixed>>
     */
    private function stationEvents(mixed $route, mixed $currentSequence = null): array
    {
        if (! is_array($route)) {
            return [];
        }

        $events = [];
        foreach ($route as $stop) {
            if (! is_array($stop) || ($stop['provenance'] ?? null) === 'predicted') {
                continue;
            }
            $reached = in_array($stop['status'] ?? null, self::REACHED, true);
            $observedHere = is_int($currentSequence) && ($stop['sequence'] ?? null) === $currentSequence && ($stop['provenance'] ?? null) === 'observed';
            if (! $reached && ! $observedHere) {
                continue;
            }
            $code = $this->code($stop['stationCode'] ?? null);
            if ($code === null || ! is_int($stop['sequence'] ?? null)) {
                continue;
            }
            $events[] = [
                'code' => $code,
                'sequence' => $stop['sequence'],
                'actual_arrival' => $this->parseTime($stop['actualArrival'] ?? null),
                'actual_departure' => $this->parseTime($stop['actualDeparture'] ?? null),
                'arrival_delay' => is_numeric($stop['delayArrival'] ?? null) ? (int) $stop['delayArrival'] : null,
                'departure_delay' => is_numeric($stop['delayDeparture'] ?? null) ? (int) $stop['delayDeparture'] : null,
            ];
        }

        return $events;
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
