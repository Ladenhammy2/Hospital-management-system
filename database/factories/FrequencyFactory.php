<?php

namespace Database\Factories;

use App\Models\Frequency;
use Illuminate\Database\Eloquent\Factories\Factory;

class FrequencyFactory extends Factory
{
    protected $model = Frequency::class;

    public function definition(): array
    {
        return [
            'code' => strtoupper(fake()->unique()->lexify('??')),
            'name' => ucwords(fake()->unique()->words(2, true)),
            'times_per_day' => fake()->numberBetween(1, 4),
            'active' => true,
        ];
    }
}
