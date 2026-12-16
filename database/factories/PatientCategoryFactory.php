<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\PatientCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PatientCategory> */
class PatientCategoryFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('PC-##??'),
            'name' => fake()->unique()->bothify('Cat-##??'),
            'default_price_list_id' => null,
            'payer_type' => fake()->randomElement(PatientCategory::PAYER_TYPES),
            'default_discount_pct' => 0,
            'requires_sponsor' => false,
            'requires_approval' => false,
            'colour_tag' => fake()->randomElement(PatientCategory::COLOURS),
            'description' => null,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
