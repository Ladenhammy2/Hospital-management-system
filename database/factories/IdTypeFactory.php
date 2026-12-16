<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\IdType;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<IdType> */
class IdTypeFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('IT-##??'),
            'name' => fake()->unique()->bothify('IdType-##??'),
            'format_pattern' => null,
            'example' => null,
            'has_expiry' => true,
            'must_be_unique' => true,
            'accepted_for_insurance' => false,
            'description' => null,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
