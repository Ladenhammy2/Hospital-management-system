<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Location;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Location> */
class LocationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('L-##??'),
            'name' => fake()->unique()->bothify('Place-##??'),
            'level' => 'country',
            'parent_id' => null,
            'moh_code' => null,
            'postal_code' => null,
            'latitude' => null,
            'longitude' => null,
            'description' => null,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
