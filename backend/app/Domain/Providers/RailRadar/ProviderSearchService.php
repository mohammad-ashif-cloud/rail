<?php

namespace App\Domain\Providers\RailRadar;

use App\Domain\Stations\Models\Station;
use App\Domain\Trains\Models\Train;

/**
 * Autocomplete against RailRadar's current train and station lists (which include services and stations
 * added after our 2016 dataset). Each result says whether RailVerse has its own page for it.
 */
class ProviderSearchService
{
    public function __construct(private readonly RailRadarClient $client) {}

    /** @return array{data: mixed, meta: array<string, mixed>} */
    public function trains(string $q, int $limit): array
    {
        return ProviderPayload::wrap($this->client->searchTrains($q, $limit), function ($d) {
            $rows = array_values(array_filter(array_map(fn ($t) => Read::train($t['number'] ?? null) ? [
                'number' => Read::train($t['number']),
                'name' => Read::str($t['name'] ?? null),
                'source' => Read::code($t['source'] ?? null) ? ['code' => Read::code($t['source']), 'name' => Read::str($t['sourceName'] ?? null)] : null,
                'destination' => Read::code($t['dest'] ?? null) ? ['code' => Read::code($t['dest']), 'name' => Read::str($t['destName'] ?? null)] : null,
                'run_days' => Read::runDays($t['runDays'] ?? null),
            ] : null, Read::list($d))));
            $known = Train::query()->whereIn('train_number', array_column($rows, 'number'))->pluck('train_number')->all();

            return array_map(fn ($r) => [...$r, 'in_dataset' => in_array($r['number'], $known, true)], $rows);
        }, 'Train list from the current timetable.');
    }

    /** @return array{data: mixed, meta: array<string, mixed>} */
    public function stations(string $q, int $limit): array
    {
        return ProviderPayload::wrap($this->client->searchStations($q, $limit), function ($d) {
            $rows = array_values(array_filter(array_map(fn ($s) => Read::code($s['code'] ?? null) ? [
                'code' => Read::code($s['code']),
                'name' => Read::str($s['name'] ?? null),
                'city' => Read::str($s['city'] ?? null),
            ] : null, Read::list($d))));
            $known = Station::query()->whereIn('code', array_column($rows, 'code'))->pluck('code')->all();

            return array_map(fn ($r) => [...$r, 'in_dataset' => in_array($r['code'], $known, true)], $rows);
        }, 'Station list from the current timetable.');
    }
}
