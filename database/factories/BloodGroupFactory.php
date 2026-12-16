<?php

namespace Database\Factories;

use App\Models\BloodGroup;
use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<BloodGroup> */
class BloodGroupFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('B-##??'),
            'name' => fake()->unique()->bothify('Group-##??'),
            'abo_group' => fake()->randomElement(['A', 'B', 'AB', 'O']),
            'rh_factor' => fake()->randomElement(['Positive', 'Negative']),
            'description' => null,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
