<?php

namespace App\Domain\Trains\Services;

use App\Domain\Providers\RailRadar\ProviderPayload;
use App\Domain\Providers\RailRadar\RailRadarClient;
use App\Domain\Providers\RailRadar\Read;
use App\Domain\Railway\Support\Geo;
use App\Domain\Railway\Support\RailwayClock;
use Carbon\CarbonImmutable;

/**
 * Train information from RailRadar's current data, normalised to our API. Every value is the provider's;
 * nothing is computed into something it did not report.
 */
class TrainInsightsService
{
    public function __construct(private readonly RailRadarClient $client) {}

    /**
     * Current timetable: running days, classes, timings and platforms.
     *
     * @return array{data: mixed, meta: array<string, mixed>}
     */
    public function schedule(string $number): array
    {
        return ProviderPayload::wrap(
            $this->client->trainDetails($number),
            fn ($d) => $this->mapSchedule($d),
            'Current timetable from RailRadar. Platforms can change on the day.',
        );
    }

    /**
     * Running days from the provider's current timetable, or null when unknown.
     *
     * @return list<string>|null
     */
    public function runningDays(string $number): ?array
    {
        $result = $this->client->trainDetails($number);
        $days = $result->ok() ? Read::runDays($result->data['train']['runDays'] ?? null) : null;

        return $days === [] ? null : $days;
    }

    /** Whether the train starts its journey on this date's weekday, or null when running days are unknown. */
    public function runsOn(string $number, CarbonImmutable $journeyDate): ?bool
    {
        $days = $this->runningDays($number);
        if ($days === null) {
            return null;
        }

        return in_array(strtolower($journeyDate->setTimezone(RailwayClock::timezone())->format('D')), $days, true);
    }

    /**
     * Railway track geometry for the train's route (a polyline following the track, not station-to-station lines).
     *
     * @return array{data: mixed, meta: array<string, mixed>}
     */
    public function track(string $number): array
    {
        return ProviderPayload::wrap(
            $this->client->routeGeometry($number, 'geojson', false, fn ($d) => $this->trimGeometry($d)),
            fn ($d) => $d,
            'Railway track geometry from RailRadar.',
        );
    }

    /**
     * Average delays and punctuality (RailRadar: NTES 7-day rolling statistics).
     *
     * @return array{data: mixed, meta: array<string, mixed>}
     */
    public function punctuality(string $number): array
    {
        return ProviderPayload::wrap(
            $this->client->delayReport($number),
            fn ($d) => $this->mapDelay($d),
            'Average delays over recent runs (NTES 7-day rolling statistics, via RailRadar). Past performance, not a prediction.',
        );
    }

    /**
     * Coach formation, for the whole train or as aligned at one station.
     *
     * @return array{data: mixed, meta: array<string, mixed>}
     */
    public function coaches(string $number, ?string $station = null): array
    {
        $result = $station
            ? $this->client->stationCoaches($number, $station)
            : $this->client->coaches($number, fn ($d) => $this->trimCoaches($d));

        return ProviderPayload::wrap(
            $result,
            fn ($d) => $this->mapCoaches($d),
            'Coach position from RailRadar. The formation can change on the day; check the platform display.',
        );
    }

    /**
     * @param  array{source: string, destination: string, journeyDate: string, classCode: string, quotaCode: string}  $query
     * @return array{data: mixed, meta: array<string, mixed>}
     */
    public function seats(string $number, array $query): array
    {
        return ProviderPayload::wrap(
            $this->client->seats($number, $query),
            fn ($d) => $this->mapSeats($d),
            'Seat availability from Indian Railways PRS via RailRadar, cached up to 5 minutes. It changes quickly; confirm on IRCTC before booking.',
        );
    }

    /**
     * @param  array{source: string, destination: string, journeyDate: string, classCode: string, quotaCode: string}  $query
     * @return array{data: mixed, meta: array<string, mixed>}
     */
    public function fare(string $number, array $query): array
    {
        return ProviderPayload::wrap(
            $this->client->fare($number, $query),
            fn ($d) => $this->mapFare($d),
            'Fare calculated by RailRadar. Dynamic fares and charges can change; IRCTC shows the price you pay.',
        );
    }

    /**
     * @param  array{date?: string, live?: bool}  $options
     * @return array{data: mixed, meta: array<string, mixed>}
     */
    public function between(string $from, string $to, array $options = []): array
    {
        return ProviderPayload::wrap(
            $this->client->trainsBetween($from, $to, $options),
            fn ($d) => $this->mapBetween($d),
            'Current timetable from RailRadar, with running days.',
        );
    }

    // ---- mapping -------------------------------------------------------------------------

    /** @return array<string, mixed>|null */
    private function mapSchedule(mixed $d): ?array
    {
        $t = is_array($d) ? ($d['train'] ?? null) : null;
        if (! is_array($t) || Read::train($t['number'] ?? null) === null) {
            return null;
        }

        return [
            'train' => [
                'number' => Read::train($t['number']),
                'name' => Read::str($t['name'] ?? null),
                'type' => Read::str($t['type'] ?? null),
                'category' => Read::str($t['category'] ?? null),
                'source' => Read::station($t['source'] ?? null),
                'destination' => Read::station($t['destination'] ?? null),
                'run_days' => Read::runDays($t['runDays'] ?? null),
                'distance_km' => Read::float($t['distance'] ?? null, 0, 6000),
                'duration_minutes' => Read::int($t['duration'] ?? null, 0, 10080),
                'average_speed_kmh' => Read::float($t['avgSpeed'] ?? null, 0, 200),
                'max_speed_kmh' => Read::float($t['maxSpeed'] ?? null, 0, 200),
                'total_halts' => Read::int($t['totalHalts'] ?? null, 0),
                'return_train' => Read::train($t['returnTrain'] ?? null),
                'classes' => array_values(array_filter(array_map(fn ($c) => Read::str($c, 4), is_array($t['classes'] ?? null) ? $t['classes'] : []))),
                'coach_position' => Read::str($t['coachPosition'] ?? null, 400),
            ],
            'route' => array_map(fn ($s) => [
                'sequence' => Read::int($s['sequence'] ?? null, 0),
                'station' => Read::station($s['station'] ?? null),
                'arrival' => Read::clock($s['arrival'] ?? null),
                'departure' => Read::clock($s['departure'] ?? null),
                'arrival_day' => Read::int($s['arrivalDay'] ?? null, 1, 7),
                'departure_day' => Read::int($s['departureDay'] ?? null, 1, 7),
                'distance_km' => Read::float($s['distance'] ?? null, 0, 6000),
                'is_halt' => Read::bool($s['isHalt'] ?? null),
                'platform' => Read::str($s['platform'] ?? null, 8),
            ], Read::list($d['route'] ?? null)),
        ];
    }

    /**
     * Keeps [lng, lat] pairs inside India; fewer than two valid points means no usable geometry.
     *
     * @return array{coordinates: list<array{0: float, 1: float}>}|null
     */
    private function trimGeometry(mixed $d): ?array
    {
        $coords = is_array($d) ? ($d['geojson']['geometry']['coordinates'] ?? null) : null;
        if (! is_array($coords)) {
            return null;
        }
        $valid = [];
        foreach ($coords as $pair) {
            if (is_array($pair) && count($pair) >= 2 && is_numeric($pair[0]) && is_numeric($pair[1])
                && Geo::withinIndia((float) $pair[1], (float) $pair[0])) {
                $valid[] = [round((float) $pair[0], 5), round((float) $pair[1], 5)];
            }
        }

        return count($valid) >= 2 ? ['coordinates' => $valid] : null;
    }

    /** @return array<string, mixed>|null */
    private function mapDelay(mixed $d): ?array
    {
        if (! is_array($d) || ! is_array($d['summary'] ?? null)) {
            return null;
        }
        $s = $d['summary'];
        $max = is_array($s['maxDelayStation'] ?? null) ? $s['maxDelayStation'] : null;

        return [
            'summary' => [
                'average_arrival_delay_minutes' => Read::int($s['averageArrivalDelayMinutes'] ?? null, -180, 4320),
                'average_departure_delay_minutes' => Read::int($s['averageDepartureDelayMinutes'] ?? null, -180, 4320),
                'punctuality_percent' => Read::float($s['punctualityPercentage'] ?? null, 0, 100),
                'max_delay_station' => $max && Read::code($max['stationCode'] ?? null) ? [
                    'code' => Read::code($max['stationCode']),
                    'name' => Read::str($max['stationName'] ?? null),
                    'delay_minutes' => Read::int($max['delayMinutes'] ?? null, -180, 4320),
                ] : null,
            ],
            'stations' => array_map(fn ($r) => [
                'sequence' => Read::int($r['sequence'] ?? null, 0),
                'code' => Read::code($r['stationCode'] ?? null),
                'name' => Read::str($r['stationName'] ?? null),
                'day' => Read::int($r['day'] ?? null, 1, 7),
                'scheduled_arrival' => Read::clock($r['scheduledArrival'] ?? null),
                'scheduled_departure' => Read::clock($r['scheduledDeparture'] ?? null),
                'average_arrival_delay_minutes' => Read::int($r['arrivalDelayMinutes'] ?? null, -180, 4320),
                'average_departure_delay_minutes' => Read::int($r['departureDelayMinutes'] ?? null, -180, 4320),
            ], Read::list($d['route'] ?? null)),
            'basis' => 'NTES 7-day rolling statistics',
        ];
    }

    /**
     * The full coaches payload is ~700 KB (per-station variations and berth blueprints); keep the formation.
     *
     * @return array<string, mixed>|null
     */
    private function trimCoaches(mixed $d): ?array
    {
        if (! is_array($d)) {
            return null;
        }

        return [
            'trainNumber' => $d['trainNumber'] ?? null,
            'totalCoaches' => $d['totalCoaches'] ?? null,
            'coachPosition' => $d['coachPosition'] ?? null,
            'rake' => $d['rake'] ?? [],
            'summary' => $d['summary'] ?? [],
            'reversals' => $d['stationVariations']['reversals'] ?? [],
        ];
    }

    /** @return array<string, mixed>|null */
    private function mapCoaches(mixed $d): ?array
    {
        if (! is_array($d) || ($rake = Read::list($d['rake'] ?? null)) === []) {
            return null;
        }
        $station = is_array($d['station'] ?? null) ? $d['station'] : null;

        return [
            'station' => $station && Read::code($station['code'] ?? null) ? [
                'code' => Read::code($station['code']),
                'name' => Read::str($station['name'] ?? null),
                'platform' => Read::str($station['platform'] ?? null, 8),
            ] : null,
            'reversal' => Read::bool($d['reversal'] ?? null),
            'total_coaches' => Read::int($d['totalCoaches'] ?? null, 0, 60),
            'formation' => Read::str($d['formation'] ?? $d['coachPosition'] ?? null, 400),
            'coaches' => array_map(fn ($c) => [
                'position' => Read::int($c['position'] ?? null, 0, 60),
                'code' => Read::str($c['code'] ?? null, 8),
                'class_type' => Read::str($c['classType'] ?? null, 8),
                'class_name' => Read::str($c['className'] ?? null, 60),
                'category' => Read::str($c['category'] ?? null, 12),
                'is_extra' => ($c['isExtra'] ?? false) === true,
            ], $rake),
            'reversals' => array_values(array_filter(Read::list($d['reversals'] ?? null))),
        ];
    }

    /** @return array<string, mixed>|null */
    private function mapSeats(mixed $d): ?array
    {
        if (! is_array($d) || ! is_array($d['calendar'] ?? null)) {
            return null;
        }

        return [
            'train_number' => Read::train($d['trainNumber'] ?? null),
            'train_name' => Read::str($d['trainName'] ?? null),
            'class_code' => Read::str($d['classCode'] ?? null, 4),
            'quota_code' => Read::str($d['quotaCode'] ?? null, 4),
            'generated_at' => Read::instant($d['generatedAt'] ?? null),
            'calendar' => array_values(array_filter(array_map(fn ($c) => Read::date($c['date'] ?? null) ? [
                'date' => Read::date($c['date']),
                'status' => Read::str($c['status'] ?? null, 40),
                // Seen in real responses: AVAILABLE, RAC, WAITLIST, REGRET (no more bookings).
                'status_code' => Read::str($c['statusCode'] ?? null, 20),
                'is_available' => Read::bool($c['isAvailable'] ?? null),
                'available_seats' => Read::int($c['availableSeats'] ?? null, 0, 2000),
                'waitlist_number' => Read::int($c['waitlistNumber'] ?? null, 0, 2000),
                'waitlist_type' => Read::str($c['waitlistType'] ?? null, 8),
            ] : null, Read::list($d['calendar'])))),
        ];
    }

    /** @return array<string, mixed>|null */
    private function mapFare(mixed $d): ?array
    {
        $b = is_array($d) ? ($d['breakdown'] ?? null) : null;
        if (! is_array($b) || Read::float($b['totalFare'] ?? null, 0) === null) {
            return null;
        }
        $breakdown = [];
        foreach (['baseFare', 'reservationCharge', 'superfastCharge', 'otherCharge', 'tatkalFare', 'goodsServiceTax',
            'cateringCharge', 'dynamicFare', 'fuelAmount', 'totalConcession', 'wpServiceTax'] as $key) {
            if (($v = Read::float($b[$key] ?? null, 0)) !== null) {
                $breakdown[strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $key))] = $v;
            }
        }

        return [
            'train_number' => Read::train($d['trainNumber'] ?? null),
            'train_name' => Read::str($d['trainName'] ?? null),
            'distance_km' => Read::float($d['distance'] ?? null, 0, 6000),
            'currency' => 'INR',
            'total_fare' => Read::float($b['totalFare'], 0),
            'breakdown' => $breakdown,
            'generated_at' => Read::instant($d['generatedAt'] ?? null),
        ];
    }

    /** @return array<string, mixed>|null */
    private function mapBetween(mixed $d): ?array
    {
        if (! is_array($d) || ! is_array($d['trains'] ?? null)) {
            return null;
        }

        return [
            'from' => Read::station($d['from'] ?? null),
            'to' => Read::station($d['to'] ?? null),
            'trains' => array_values(array_filter(array_map(function ($t) {
                $train = is_array($t['train'] ?? null) ? $t['train'] : [];
                if (Read::train($train['number'] ?? null) === null) {
                    return null;
                }
                $live = is_array($t['live'] ?? null) ? $t['live'] : null;

                return [
                    'number' => Read::train($train['number']),
                    'name' => Read::str($train['name'] ?? null),
                    'type' => Read::str($train['type'] ?? null),
                    'run_days' => Read::runDays($train['runDays'] ?? null),
                    'departs' => Read::clock($t['from']['departure'] ?? null),
                    'departure_day' => Read::int($t['from']['day'] ?? null, 1, 7),
                    'arrives' => Read::clock($t['to']['arrival'] ?? null),
                    'arrival_day' => Read::int($t['to']['day'] ?? null, 1, 7),
                    'distance_km' => Read::float($t['distance'] ?? null, 0, 6000),
                    'duration_minutes' => Read::int($t['duration'] ?? null, 0, 10080),
                    'halts_between' => Read::int($t['totalHaltsBetween'] ?? null, 0),
                    'live' => $live ? [
                        // Seen: upcoming, not-running, at-station, departed, not-started.
                        'type' => Read::str($live['type'] ?? null, 20),
                        'start_date' => Read::date($live['startDate'] ?? null),
                        'expected_arrival' => Read::instant($live['expectedArrivalTime'] ?? null),
                        'platform' => Read::str($live['platform'] ?? null, 8),
                        'delay_minutes' => Read::int($live['delayMinutes'] ?? null, -180, 4320),
                    ] : null,
                ];
            }, Read::list($d['trains'])))),
        ];
    }
}
