<?php

namespace Database\Factories;

use App\Domain\Routes\Models\TrainRoute;
use App\Domain\Stations\Models\Station;
use App\Domain\Trains\Models\Train;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TrainRoute>
 */
class TrainRouteFactory extends Factory
{
    protected $model = TrainRoute::class;

    public function definition(): array
    {
        return [
            'train_id' => Train::factory(),
            'station_id' => Station::factory(),
            'sequence' => 1,
            'day_offset' => 1,
            'arrival_time' => null,
            'departure_time' => '10:00:00',
            'halt_minutes' => null,
        ];
    }
}
