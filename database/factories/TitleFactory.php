<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Title;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Title> */
class TitleFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('T-##??'),
            'name' => fake()->unique()->bothify('Title-##??'),
            'gender_id' => null,
            'is_professional' => false,
            'description' => null,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
