<?php

namespace Database\Factories;

use App\Domain\Trains\Models\Train;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test fixtures only. Numbers start with 9 and names start with "Test".
 *
 * @extends Factory<Train>
 */
class TrainFactory extends Factory
{
    protected $model = Train::class;

    public function definition(): array
    {
        return [
            'train_number' => '9'.$this->faker->unique()->numerify('####'),
            'name' => 'Test Express '.$this->faker->unique()->numberBetween(1, 99999),
            'train_type' => 'Exp',
            'railway_zone' => 'TZ',
            'distance_km' => 300,
            'is_active' => true,
            'data_source' => 'test-fixture',
        ];
    }
}
