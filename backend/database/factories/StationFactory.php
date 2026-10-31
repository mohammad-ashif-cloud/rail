<?php

namespace Database\Factories;

use App\Domain\Stations\Models\Station;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test fixtures only. Codes start with "T" plus digits and names start with "Test" so they
 * can never be mistaken for real stations.
 *
 * @extends Factory<Station>
 */
class StationFactory extends Factory
{
    protected $model = Station::class;

    public function definition(): array
    {
        return [
            'code' => 'T'.$this->faker->unique()->numerify('####'),
            'name' => 'Test Station '.$this->faker->unique()->numberBetween(1, 99999),
            'latitude' => $this->faker->randomFloat(6, 10, 30),
            'longitude' => $this->faker->randomFloat(6, 72, 88),
            'state' => 'Test State',
            'railway_zone' => 'TZ',
            'data_source' => 'test-fixture',
        ];
    }

    public function at(float $lat, float $lng): static
    {
        return $this->state(['latitude' => $lat, 'longitude' => $lng]);
    }

    public function withoutCoordinates(): static
    {
        return $this->state(['latitude' => null, 'longitude' => null]);
    }
}
