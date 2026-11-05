<?php

namespace App\Domain\Providers\RailRadar;

use App\Domain\Providers\Exceptions\ProviderException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Raw HTTP to the RailRadar API: auth, envelope check and error mapping. No guard and no cache:
 * use RailRadarClient (or ProviderManager for live status) for those.
 */
class RailRadarTransport
{
    public function isConfigured(): bool
    {
        return (bool) config('railverse.providers.railradar.enabled')
            && filled(config('railverse.providers.railradar.api_key'));
    }

    /**
     * One raw HTTP request (no guard, no cache). 404 is an answer ("not found"), not a failure.
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $body
     * @return array{found: bool, body: array<string, mixed>}
     *
     * @throws ProviderException
     */
    public function send(string $method, string $path, array $query = [], ?array $body = null): array
    {
        $config = config('railverse.providers.railradar');
        $query = self::normalise($query);

        try {
            $request = Http::baseUrl($config['base_url'])
                ->withToken($config['api_key'])
                ->acceptJson()
                ->timeout($config['timeout']);
            $response = $method === 'POST'
                ? $request->withQueryParameters($query)->post($path, $body ?? [])
                : $request->get($path, $query);
        } catch (ConnectionException) {
            // The exception message would contain the URL (and so a PNR): never pass it on.
            throw new ProviderException('Connection to RailRadar failed');
        }

        if ($response->status() === 404) {
            return ['found' => false, 'body' => []];
        }
        if ($response->status() === 429) {
            throw $this->rateLimited($response);
        }
        if (! $response->successful()) {
            throw new ProviderException('RailRadar responded with HTTP '.$response->status(), $response->status());
        }

        $json = $response->json();
        if (! is_array($json) || ! array_key_exists('success', $json)) {
            throw ProviderException::invalidResponse('missing envelope', $response->status());
        }
        if ($json['success'] !== true || ! array_key_exists('data', $json)) {
            throw ProviderException::invalidResponse('success=false', $response->status());
        }

        return ['found' => true, 'body' => $json];
    }

    /** Back-off when the monthly quota is used up; renewal is manual, so check again a few times a day. */
    private const QUOTA_EXHAUSTED_BACKOFF_SECONDS = 21600;

    private function rateLimited(Response $response): ProviderException
    {
        if ($response->header('x-ratelimit-remaining-month') === '0') {
            return new ProviderException('RailRadar monthly quota exhausted', 429, self::QUOTA_EXHAUSTED_BACKOFF_SECONDS);
        }
        $retryAfter = $response->header('Retry-After');

        return new ProviderException('RailRadar rate limit reached', 429, is_numeric($retryAfter) ? max(1, min((int) $retryAfter, 3600)) : 60);
    }

    /**
     * RailRadar expects booleans as "true"/"false"; nulls are dropped; keys are sorted for stable cache keys.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, scalar>
     */
    public static function normalise(array $query): array
    {
        $out = [];
        foreach ($query as $k => $v) {
            if ($v === null) {
                continue;
            }
            $out[$k] = is_bool($v) ? ($v ? 'true' : 'false') : $v;
        }
        ksort($out);

        return $out;
    }
}
