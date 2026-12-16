<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\EducationLevel;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EducationLevel> */
class EducationLevelFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('E-##??'),
            'name' => fake()->unique()->bothify('Level-##??'),
            'rank' => fake()->numberBetween(0, 90),
            'description' => null,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
