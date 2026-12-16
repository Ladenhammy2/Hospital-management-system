<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Religion;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Religion> */
class ReligionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('R-##??'),
            'name' => fake()->unique()->bothify('Religion-##??'),
            'description' => null,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
