<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\ReferralSource;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ReferralSource> */
class ReferralSourceFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('RS-##??'),
            'name' => fake()->unique()->bothify('Source-##??'),
            'source_type' => fake()->randomElement(ReferralSource::SOURCE_TYPES),
            'requires_referral_document' => false,
            'description' => null,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
