<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Occupation;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Occupation> */
class OccupationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('O-##??'),
            'name' => fake()->unique()->bothify('Occupation-##??'),
            'occupation_group' => null,
            'description' => null,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
