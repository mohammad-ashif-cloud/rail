<?php

namespace App\Domain\Tracking\Services;

use App\Domain\Providers\RailRadar\ProviderPayload;
use App\Domain\Providers\RailRadar\RailRadarClient;
use App\Domain\Providers\RailRadar\Read;
use App\Domain\Trains\Models\Train;

/**
 * Active cancellations, partial cancellations, diversions and reschedules reported by Indian Railways,
 * via RailRadar. One cached list serves every page (10 minutes).
 */
class DisruptionService
{
    public const TYPES = ['all', 'cancelled', 'rescheduled', 'diverted', 'partially_cancelled', 'partial_source', 'partial_destination'];

    private const NOTICE = 'Cancellations, diversions and reschedules reported by Indian Railways, via RailRadar. Check official sources before travelling.';

    public function __construct(private readonly RailRadarClient $client) {}

    /** @return array{data: mixed, meta: array<string, mixed>} */
    public function list(string $type = 'all'): array
    {
        return ProviderPayload::wrap($this->client->exceptions($type), fn ($d) => $this->map($d), self::NOTICE);
    }

    /** @return array{data: mixed, meta: array<string, mixed>} */
    public function summary(): array
    {
        return ProviderPayload::wrap($this->client->exceptionsSummary(), fn ($d) => is_array($d) ? $this->mapSummary($d) : null, self::NOTICE);
    }

    /**
     * Active exceptions for one train (from the same cached list; no extra provider call per train).
     *
     * @return array{data: mixed, meta: array<string, mixed>}
     */
    public function forTrain(string $number): array
    {
        $payload = $this->list();
        if ($payload['data'] !== null) {
            $payload['data'] = array_values(array_filter($payload['data']['trains'], fn ($t) => $t['number'] === strtoupper($number)));
        }

        return $payload;
    }

    /** @return array<string, mixed>|null */
    private function map(mixed $d): ?array
    {
        if (! is_array($d) || ! is_array($d['trains'] ?? null)) {
            return null;
        }

        $trains = array_values(array_filter(array_map(fn ($t) => $this->mapTrain($t), Read::list($d['trains']))));
        // Whether RailVerse has a page for the train (services newer than the 2016 dataset do not).
        $known = Train::query()->whereIn('train_number', array_column($trains, 'number'))->pluck('train_number')->flip();

        return [
            'summary' => is_array($d['summary'] ?? null) ? $this->mapSummary($d['summary']) : null,
            'trains' => array_map(fn ($t) => [...$t, 'in_dataset' => $known->has($t['number'])], $trains),
        ];
    }

    /**
     * @param  array<string, mixed>  $s
     * @return array<string, mixed>
     */
    private function mapSummary(array $s): array
    {
        return [
            'total' => Read::int($s['total'] ?? null, 0),
            'cancelled' => Read::int($s['cancelled'] ?? null, 0),
            'partially_cancelled' => Read::int($s['partiallyCancelled'] ?? null, 0),
            'partial_source' => Read::int($s['partialSource'] ?? null, 0),
            'partial_destination' => Read::int($s['partialDestination'] ?? null, 0),
            'diverted' => Read::int($s['diverted'] ?? null, 0),
            'rescheduled' => Read::int($s['rescheduled'] ?? null, 0),
            'updated_at' => Read::instant($s['updatedAt'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $t
     * @return array<string, mixed>|null
     */
    private function mapTrain(array $t): ?array
    {
        if (($number = Read::train($t['trainNumber'] ?? null)) === null) {
            return null;
        }
        $r = is_array($t['rescheduled'] ?? null) ? $t['rescheduled'] : null;
        $p = is_array($t['partiallyCancelled'] ?? null) ? $t['partiallyCancelled'] : null;
        $v = is_array($t['diverted'] ?? null) ? $t['diverted'] : null;

        return [
            'number' => $number,
            'name' => Read::str($t['trainName'] ?? null),
            'type' => Read::str($t['trainType'] ?? null),
            'journey_date' => Read::date($t['startDate'] ?? null),
            'source' => Read::station($t['sourceStation'] ?? null) ?? (Read::code($t['sourceStationCode'] ?? null) ? ['code' => Read::code($t['sourceStationCode']), 'name' => null] : null),
            'destination' => Read::station($t['destinationStation'] ?? null) ?? (Read::code($t['destinationStationCode'] ?? null) ? ['code' => Read::code($t['destinationStationCode']), 'name' => null] : null),
            // Seen: CANCELLED, PARTIALLY_CANCELLED, DIVERTED, RESCHEDULED, MULTIPLE.
            'primary_type' => Read::str($t['primaryType'] ?? null, 30),
            'running_status' => Read::str($t['status'] ?? null, 30),
            'message' => Read::str($t['message'] ?? null, 300),
            'exceptions' => array_values(array_filter(array_map(fn ($e) => Read::str($e['type'] ?? null, 30) ? [
                'type' => Read::str($e['type'], 30),
                'message' => Read::str($e['message'] ?? null, 300),
            ] : null, Read::list($t['exceptions'] ?? null)))),
            'rescheduled' => $r ? [
                'station' => Read::station($r['station'] ?? null),
                'new_departure_time' => Read::clock($r['newDepartureTime'] ?? null),
                // The provider sends "02-Nov" (no year); passed on as given.
                'new_departure_date' => Read::str($r['newDepartureDate'] ?? null, 12),
                'delay_minutes' => Read::int($r['delayMinutes'] ?? null, 0, 4320),
            ] : null,
            'partially_cancelled' => $p ? [
                'change' => Read::str($p['changeType'] ?? null, 20),
                'cancelled_from' => Read::code($p['cancelledFrom']['code'] ?? null),
                'cancelled_to' => Read::code($p['cancelledTo']['code'] ?? null),
                'new_station' => Read::code($p['newStation']['code'] ?? null),
                'short_originated' => Read::bool($p['shortOriginated'] ?? null),
                'short_terminated' => Read::bool($p['shortTerminated'] ?? null),
            ] : null,
            'diverted' => $v ? [
                'from' => Read::station($v['diversionFrom'] ?? null),
                'to' => Read::station($v['diversionTo'] ?? null),
                'distance_km' => Read::float($v['distanceKm'] ?? null, 0, 6000),
                'skipped_station_codes' => array_values(array_filter(array_map(fn ($c) => Read::code($c), is_array($v['cancelledStationCodes'] ?? null) ? $v['cancelledStationCodes'] : []))),
                'via' => array_values(array_filter(array_map(fn ($s) => Read::code($s['stationCode'] ?? null) ? [
                    'code' => Read::code($s['stationCode']),
                    'name' => Read::str($s['stationName'] ?? null),
                    'is_halt' => Read::bool($s['isHalt'] ?? null),
                ] : null, Read::list($v['divertedStations'] ?? null)))),
            ] : null,
            'updated_at' => Read::instant($t['lastUpdatedAt'] ?? null),
        ];
    }
}
