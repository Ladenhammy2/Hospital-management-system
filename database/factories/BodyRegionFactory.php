<?php

namespace Database\Factories;

use App\Models\BodyRegion;
use Illuminate\Database\Eloquent\Factories\Factory;

class BodyRegionFactory extends Factory
{
    protected $model = BodyRegion::class;

    public function definition(): array
    {
        return [
            'code' => 'REG-'.fake()->unique()->numberBetween(1000, 99999999),
            'name' => ucwords(fake()->unique()->words(2, true)).' region',
            'active' => true,
        ];
    }
}
