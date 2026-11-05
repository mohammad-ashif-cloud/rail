<?php

namespace App\Domain\Providers\RailRadar;

use App\Domain\Providers\Services\ProviderManager;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Client for the RailRadar API (https://railradar.in/docs): one method per documented endpoint.
 *
 * Every request goes through ProviderManager::guarded() (active + configured check, circuit breaker,
 * back-off on 429, shared daily budget, sync log) and is cached for the endpoint's TTL. Endpoint names,
 * not URLs, are logged, so personal data in a path (a PNR) never reaches the logs. PNR results are never cached.
 *
 * Field mappings were checked against real responses on 2026-11-02 (see tests/Fixtures/railradar); endpoints
 * marked "unverified" have only been mapped from the documentation.
 */
class RailRadarClient
{
    public const KEY = 'railradar';

    /** Cache lifetimes in seconds. Static reference data is cached long to save quota. */
    public const TTL_GEOMETRY = 604800;      // 7 days

    public const TTL_SCHEDULE = 86400;

    public const TTL_DELAY = 43200;          // RailRadar itself refreshes this every 12 h

    public const TTL_COACHES = 86400;

    public const TTL_SEATS = 300;

    public const TTL_FARE = 21600;

    public const TTL_EXCEPTIONS = 600;

    public const TTL_BOARD = 43200;

    public const TTL_LIVE_BOARD = 120;

    public const TTL_SEARCH = 86400;

    public const TTL_LOOKUP = 86400;

    public const TTL_LEGACY = 3600;

    public const TTL_JOURNEY = 600;

    /** A 404 is remembered briefly so repeated misses do not spend quota. */
    private const NOT_FOUND_TTL = 600;

    public function __construct(private readonly ProviderManager $providers, private readonly RailRadarTransport $transport) {}

    public function isEnabled(): bool
    {
        return $this->transport->isConfigured();
    }

    // ---- Smart journey planner -------------------------------------------------------------

    /** @param  array<string, mixed>  $body  { stops: [{ station, stayDays? }], maxTransfers? } (unverified) */
    public function planJourney(array $body): RailRadarResult
    {
        return $this->fetch('journeys.plan', 'POST', '/journeys/plan', [], $body, self::TTL_JOURNEY);
    }

    /** @param  list<array{train: string, station: string}>  $pairs  (unverified) */
    public function journeyOverlay(array $pairs): RailRadarResult
    {
        return $this->fetch('journeys.overlay', 'POST', '/journeys/overlay', [], ['pairs' => $pairs], self::TTL_JOURNEY);
    }

    // ---- Trains & schedules ----------------------------------------------------------------

    public function trainDetails(string $number, bool $haltsOnly = false, ?Closure $transform = null): RailRadarResult
    {
        return $this->fetch('trains.details', 'GET', '/trains/'.$this->seg($number), ['haltsOnly' => $haltsOnly], null, self::TTL_SCHEDULE, $transform);
    }

    /** @param  array<string, mixed>  $options  date, authoritative, haltsOnly, geometry, format, includeCoordinates */
    public function liveStatus(string $number, array $options = []): RailRadarResult
    {
        return $this->fetch('trains.live', 'GET', '/trains/'.$this->seg($number).'/live', $options, null, (int) config('railverse.providers.cache_seconds'));
    }

    public function routeGeometry(string $number, string $format = 'geojson', bool $stops = false, ?Closure $transform = null): RailRadarResult
    {
        return $this->fetch('trains.route', 'GET', '/trains/'.$this->seg($number).'/route', ['format' => $format, 'stops' => $stops], null, self::TTL_GEOMETRY, $transform);
    }

    public function delayReport(string $number, string $lang = 'en'): RailRadarResult
    {
        return $this->fetch('trains.delay', 'GET', '/trains/'.$this->seg($number).'/delay', ['lang' => $lang], null, self::TTL_DELAY);
    }

    public function coaches(string $number, ?Closure $transform = null): RailRadarResult
    {
        return $this->fetch('trains.coaches', 'GET', '/trains/'.$this->seg($number).'/coaches', [], null, self::TTL_COACHES, $transform);
    }

    public function stationCoaches(string $number, string $station): RailRadarResult
    {
        return $this->fetch('trains.coaches.station', 'GET', '/trains/'.$this->seg($number).'/coaches/'.$this->seg($station), [], null, self::TTL_COACHES);
    }

    /** @param  array{source: string, destination: string, journeyDate: string, classCode: string, quotaCode?: string}  $query */
    public function seats(string $number, array $query): RailRadarResult
    {
        return $this->fetch('trains.seats', 'GET', '/trains/'.$this->seg($number).'/seats', $query, null, self::TTL_SEATS);
    }

    /** @param  array{source: string, destination: string, journeyDate: string, classCode: string, quotaCode?: string}  $query */
    public function fare(string $number, array $query): RailRadarResult
    {
        return $this->fetch('trains.fare', 'GET', '/trains/'.$this->seg($number).'/fare', $query, null, self::TTL_FARE);
    }

    public function exceptions(string $type = 'all'): RailRadarResult
    {
        return $this->fetch('trains.exceptions', 'GET', '/trains/exceptions', ['type' => $type], null, self::TTL_EXCEPTIONS);
    }

    public function exceptionsSummary(): RailRadarResult
    {
        return $this->fetch('trains.exceptions.summary', 'GET', '/trains/exceptions/summary', [], null, self::TTL_EXCEPTIONS);
    }

    /** @param  array<string, mixed>  $options  date, type, category, byCity, live */
    public function trainsBetween(string $from, string $to, array $options = []): RailRadarResult
    {
        $ttl = ! empty($options['live']) ? self::TTL_LIVE_BOARD : self::TTL_SCHEDULE;

        return $this->fetch('trains.between', 'GET', '/trains/between/'.$this->seg($from).'/'.$this->seg($to), $options, null, $ttl);
    }

    // ---- PNR (personal data: never cached, never logged with the number) --------------------

    public function pnrStatus(string $pnr): RailRadarResult
    {
        return $this->fetch('pnr.status', 'GET', '/pnr/'.$this->seg($pnr), [], null, 0);
    }

    public function pnrPrediction(string $pnr): RailRadarResult
    {
        return $this->fetch('pnr.prediction', 'GET', '/pnr/'.$this->seg($pnr).'/prediction', [], null, 0);
    }

    // ---- Station boards --------------------------------------------------------------------

    public function stationBoard(string $code, bool $includeIntermediate = false): RailRadarResult
    {
        return $this->fetch('stations.trains', 'GET', '/stations/'.$this->seg($code).'/trains', ['includeIntermediate' => $includeIntermediate], null, self::TTL_BOARD);
    }

    public function stationLiveBoard(string $code, int $hours = 4, bool $includeIntermediate = false): RailRadarResult
    {
        return $this->fetch('stations.live', 'GET', '/stations/'.$this->seg($code).'/live', ['hours' => $hours, 'includeIntermediate' => $includeIntermediate], null, self::TTL_LIVE_BOARD);
    }

    // ---- Lookup & search -------------------------------------------------------------------

    public function searchStations(string $q, int $limit = 10): RailRadarResult
    {
        return $this->fetch('lookup.search.stations', 'GET', '/lookup/search/stations', ['q' => $q, 'limit' => $limit], null, self::TTL_SEARCH);
    }

    public function searchTrains(string $q, int $limit = 10): RailRadarResult
    {
        return $this->fetch('lookup.search.trains', 'GET', '/lookup/search/trains', ['q' => $q, 'limit' => $limit], null, self::TTL_SEARCH);
    }

    /**
     * Directory, NTES, compressed and suburban lookups. Their query parameters are passed through as
     * given (unverified; see the RailRadar docs for each).
     *
     * @param  'stations'|'trains'|'trains/prs'|'trains/filter'|'trains/categories'|'trains/types'|'trains/ntes'|'stations/ntes'|'stations/compressed'|'trains/compressed'|'trains/prs/compressed'|'trains/local'|'trains/local/cities'  $resource
     * @param  array<string, mixed>  $query
     */
    public function lookup(string $resource, array $query = []): RailRadarResult
    {
        if (! in_array($resource, self::LOOKUPS, true)) {
            throw new \InvalidArgumentException("Unknown RailRadar lookup [{$resource}]");
        }

        return $this->fetch('lookup.'.str_replace('/', '.', $resource), 'GET', '/lookup/'.$resource, $query, null, self::TTL_LOOKUP);
    }

    public const LOOKUPS = [
        'stations', 'trains', 'trains/prs', 'trains/filter', 'trains/categories', 'trains/types', 'trains/ntes',
        'stations/ntes', 'stations/compressed', 'trains/compressed', 'trains/prs/compressed', 'trains/local', 'trains/local/cities',
    ];

    // ---- Legacy feeds (kept by RailRadar for older clients; unverified) --------------------

    /** @param  array<string, mixed>  $query */
    public function legacy(string $resource, array $query = []): RailRadarResult
    {
        if (! in_array($resource, self::LEGACY, true) && ! preg_match('#^trains/[0-9A-Za-z]{4,6}$#', $resource)) {
            throw new \InvalidArgumentException("Unknown RailRadar legacy feed [{$resource}]");
        }
        $name = str_starts_with($resource, 'trains/') && ! in_array($resource, self::LEGACY, true) ? 'legacy.trains.details' : 'legacy.'.str_replace('/', '.', $resource);

        return $this->fetch($name, 'GET', '/legacy/'.$resource, $query, null, self::TTL_LEGACY);
    }

    public const LEGACY = ['stations/all-kvs', 'trains/all-kvs', 'trains/between', 'modules/shipping/find-trains', 'trains/live-map'];

    // ---- Transport ---------------------------------------------------------------------------

    /**
     * Guarded, cached request. `$transform` shapes `data` before it is cached (e.g. to trim a large payload).
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $body
     */
    public function fetch(string $endpoint, string $method, string $path, array $query, ?array $body, int $ttl, ?Closure $transform = null): RailRadarResult
    {
        if (! $this->isEnabled()) {
            return new RailRadarResult(RailRadarResult::DISABLED);
        }

        $query = RailRadarTransport::normalise($query);
        $cacheKey = 'railradar:'.$endpoint.':'.sha1($method.' '.$path.'?'.http_build_query($query).'#'.json_encode($body));
        if ($ttl > 0 && is_array($cached = Cache::get($cacheKey))) {
            return RailRadarResult::fromCache($cached);
        }

        $response = $this->providers->guarded(self::KEY, $endpoint, fn () => $this->transport->send($method, $path, $query, $body));
        if ($response === false) {
            return new RailRadarResult(RailRadarResult::UNAVAILABLE);
        }

        $fetchedAt = CarbonImmutable::now('UTC')->toIso8601String();
        $result = $response['found']
            ? new RailRadarResult(RailRadarResult::OK, $transform ? $transform($response['body']['data']) : $response['body']['data'], $fetchedAt, $this->metaSource($response['body']))
            : new RailRadarResult(RailRadarResult::NOT_FOUND, null, $fetchedAt);

        if ($ttl > 0) {
            Cache::put($cacheKey, $result->toCache(), $result->ok() ? $ttl : min($ttl, self::NOT_FOUND_TTL));
        }

        return $result;
    }

    /** @param  array<string, mixed>  $body */
    private function metaSource(array $body): ?string
    {
        $source = $body['meta']['source'] ?? null;

        return is_string($source) ? mb_substr($source, 0, 40) : null;
    }

    private function seg(string $value): string
    {
        return rawurlencode(strtoupper(trim($value)));
    }
}
