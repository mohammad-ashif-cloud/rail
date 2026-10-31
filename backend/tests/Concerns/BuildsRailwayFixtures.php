<?php

namespace Tests\Concerns;

use App\Domain\Providers\Models\RailwayProvider;
use App\Domain\Routes\Models\TrainRoute;
use App\Domain\Stations\Models\Station;
use App\Domain\Trains\Models\Train;

/**
 * Synthetic test fixtures only ("Test …" names, codes starting with T, numbers starting with 9).
 */
trait BuildsRailwayFixtures
{
    /**
     * @param  list<array{0: string, 1: ?float, 2: ?float, 3: ?string, 4: ?string, 5?: int}>  $stops
     *                                                                                                [code, lat, lng, arrival, departure, day]
     */
    protected function makeTrain(string $number, array $stops, array $attributes = []): Train
    {
        $stations = [];
        foreach ($stops as [$code, $lat, $lng]) {
            $stations[$code] ??= Station::query()->where('code', $code)->first()
                ?? Station::factory()->create(['code' => $code, 'name' => 'Test Station '.$code, 'latitude' => $lat, 'longitude' => $lng]);
        }

        $first = $stations[$stops[0][0]];
        $last = $stations[$stops[count($stops) - 1][0]];

        $train = Train::factory()->create([
            'train_number' => $number,
            'source_station_id' => $first->id,
            'destination_station_id' => $last->id,
            ...$attributes,
        ]);

        foreach (array_values($stops) as $i => $stop) {
            [$code, , , $arrival, $departure] = $stop;
            $halt = null;
            if ($arrival && $departure) {
                $halt = (strtotime($departure) - strtotime($arrival)) / 60;
                $halt = $halt < 0 ? $halt + 1440 : $halt;
            }
            TrainRoute::factory()->create([
                'train_id' => $train->id,
                'station_id' => $stations[$code]->id,
                'sequence' => $i + 1,
                'day_offset' => $stop[5] ?? 1,
                'arrival_time' => $arrival,
                'departure_time' => $departure,
                'halt_minutes' => $halt,
            ]);
        }

        return $train->fresh();
    }

    /** A simple 3-halt test line with a pass-through point between B and C. */
    protected function makeLine(string $number = '90001'): Train
    {
        return $this->makeTrain($number, [
            ['TAAA', 20.0, 75.0, null, '10:00:00'],
            ['TBBB', 21.0, 76.0, '11:00:00', '11:10:00'],
            ['TPAS', 21.5, 76.5, '11:40:00', '11:40:00'],
            ['TCCC', 22.0, 77.0, '12:10:00', null],
        ]);
    }

    protected function seedProviders(): void
    {
        RailwayProvider::query()->create(['key' => 'railradar', 'name' => 'RailRadar API', 'priority' => 10, 'is_active' => true]);
        RailwayProvider::query()->create(['key' => 'demo', 'name' => 'Demo provider (development only)', 'priority' => 900, 'is_active' => true]);
    }
}
