<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Gender;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Gender> */
class GenderFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('G-##??'),
            'standard_code' => fake()->randomElement(['M', 'F', 'O', 'U']),
            'name' => fake()->unique()->bothify('Gender-##??'),
            'description' => null,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
