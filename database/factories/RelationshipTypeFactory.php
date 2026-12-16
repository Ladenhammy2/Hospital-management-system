<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\RelationshipType;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<RelationshipType> */
class RelationshipTypeFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('RT-##??'),
            'name' => fake()->unique()->bothify('Rel-##??'),
            'inverse_id' => null,
            'can_be_nok' => true,
            'can_be_guarantor' => false,
            'description' => null,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
