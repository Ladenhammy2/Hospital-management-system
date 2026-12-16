<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Location;
use App\Models\Nationality;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Nationality> */
class NationalityFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('N-##??'),
            'name' => fake()->unique()->bothify('Nation-##??'),
            'country_id' => Location::factory()->state(['level' => 'country']),
            'iso_code' => fake()->unique()->lexify('??'),
            'description' => null,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
