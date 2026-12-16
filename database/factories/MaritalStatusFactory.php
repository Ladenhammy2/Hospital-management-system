<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\MaritalStatus;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MaritalStatus> */
class MaritalStatusFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('M-##??'),
            'name' => fake()->unique()->bothify('Status-##??'),
            'description' => null,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
