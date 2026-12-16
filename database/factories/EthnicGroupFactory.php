<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\EthnicGroup;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EthnicGroup> */
class EthnicGroupFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('G-##??'),
            'name' => fake()->unique()->bothify('Group-##??'),
            'parent_id' => null,
            'region_id' => null,
            'description' => null,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
