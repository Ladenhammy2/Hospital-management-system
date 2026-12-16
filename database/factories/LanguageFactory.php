<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Language;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Language> */
class LanguageFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('LG-##??'),
            'name' => fake()->unique()->bothify('Tongue-##??'),
            'iso_code' => fake()->unique()->lexify('??'),
            'is_available' => false,
            'description' => null,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
