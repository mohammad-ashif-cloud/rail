<?php

namespace App\Domain\Providers\Adapters;

use App\Domain\Providers\Contracts\RailwayDataProvider;
use App\Domain\Providers\Data\ProviderLiveStatus;
use App\Domain\Providers\Exceptions\ProviderException;
use App\Domain\Railway\Enums\LocationType;
use App\Domain\Railway\Enums\RunningStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Adapter for the RailRadar API (https://railradar.in/docs).
 *
 * Disabled unless RAILRADAR_ENABLED=true and RAILRADAR_API_KEY is set.
 *
 * Publicly documented: base URL https://api.railradar.in/v1, Bearer auth, GET /trains/{number}/live,
 * envelope { success, data: { trainNumber, trainName, status, delayMinutes }, meta: { timestamp, source } }.
 *
 * NOT publicly documented (verify against a real response before enabling in production):
 * the coordinate fields (`data.currentLocation.latitude|longitude`), station fields
 * (`data.lastStation.code`, `data.nextStation.code`), `data.speedKmh` and `data.lastUpdatedAt`.
 * Absent fields are treated as unavailable; nothing is inferred from them.
 */
class RailRadarProvider implements RailwayDataProvider
{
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

        $lat = $this->number($data['currentLocation']['latitude'] ?? null);
        $lng = $this->number($data['currentLocation']['longitude'] ?? null);

        return new ProviderLiveStatus(
            trainNumber: $trainNumber,
            journeyDate: $journeyDate->format('Y-m-d'),
            reportedAt: $reportedAt,
            runningStatus: $this->mapStatus($data['status'] ?? null),
            locationType: LocationType::Reported,
            latitude: $lat,
            longitude: $lng,
            delayMinutes: is_numeric($data['delayMinutes'] ?? null) ? (int) $data['delayMinutes'] : null,
            speedKmh: is_numeric($data['speedKmh'] ?? null) ? (int) $data['speedKmh'] : null,
            lastStationCode: $this->code($data['lastStation']['code'] ?? null),
            nextStationCode: $this->code($data['nextStation']['code'] ?? null),
            statusText: is_string($data['status'] ?? null) ? mb_substr($data['status'], 0, 255) : null,
        );
    }

    private function mapStatus(mixed $status): RunningStatus
    {
        $s = is_string($status) ? strtolower($status) : '';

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
