<?php

namespace App\Domain\Stations\Services;

use App\Domain\Providers\RailRadar\ProviderPayload;
use App\Domain\Providers\RailRadar\RailRadarClient;
use App\Domain\Providers\RailRadar\Read;

/**
 * Live arrivals/departures at a station from RailRadar: trains from 4 h ago to `hours` ahead, with the
 * provider's expected times and delays. Expected times are the provider's, never computed here.
 */
class StationLiveBoardService
{
    public function __construct(private readonly RailRadarClient $client) {}

    /** @return array{data: mixed, meta: array<string, mixed>} */
    public function board(string $code, int $hours = 4): array
    {
        return ProviderPayload::wrap(
            $this->client->stationLiveBoard($code, $hours),
            fn ($d) => $this->map($d),
            'Live station board from RailRadar (crowdsourced and official running information; it may lag). Expected times are as reported.',
        );
    }

    /** @return array<string, mixed>|null */
    private function map(mixed $d): ?array
    {
        if (! is_array($d) || ! is_array($d['trains'] ?? null)) {
            return null;
        }
        $w = is_array($d['window'] ?? null) ? $d['window'] : [];

        return [
            'window' => [
                'from' => Read::clock($w['from'] ?? null),
                'to' => Read::clock($w['to'] ?? null),
                'hours_back' => Read::int($w['hoursBack'] ?? null, 0, 24),
                'hours_ahead' => Read::int($w['hoursAhead'] ?? null, 0, 24),
            ],
            'trains' => array_values(array_filter(array_map(function ($t) {
                $train = is_array($t['train'] ?? null) ? $t['train'] : [];
                if (Read::train($train['number'] ?? null) === null) {
                    return null;
                }
                $stop = is_array($t['stop'] ?? null) ? $t['stop'] : [];
                $live = is_array($t['live'] ?? null) ? $t['live'] : null;

                return [
                    'number' => Read::train($train['number']),
                    'name' => Read::str($train['name'] ?? null),
                    'type' => Read::str($train['type'] ?? null),
                    'from' => Read::code($train['source'] ?? null),
                    'to' => Read::code($train['destination'] ?? null),
                    'scheduled_arrival' => Read::clock($stop['arrival'] ?? null),
                    'scheduled_departure' => Read::clock($stop['departure'] ?? null),
                    'day' => Read::int($stop['day'] ?? null, 1, 7),
                    'is_halt' => Read::bool($stop['isHalt'] ?? null),
                    'platform' => Read::str($live['platform'] ?? $stop['platform'] ?? null, 8),
                    'live' => $live ? [
                        // Seen: at-station, departed, upcoming, not-started (docs also list scheduled).
                        'state' => Read::str($live['type'] ?? null, 20),
                        'journey_date' => Read::date($live['startDate'] ?? null),
                        'expected_arrival' => Read::instant($live['expectedArrivalTime'] ?? null),
                        'expected_departure' => Read::instant($live['expectedDepartureTime'] ?? null),
                        'delay_minutes' => Read::int($live['delayMinutes'] ?? null, -180, 4320),
                    ] : null,
                ];
            }, Read::list($d['trains'])))),
        ];
    }
}
