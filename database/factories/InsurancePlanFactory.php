<?php

namespace Database\Factories;

use App\Models\InsurancePlan;
use App\Models\Sponsor;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<InsurancePlan> */
class InsurancePlanFactory extends Factory
{
    protected $model = InsurancePlan::class;

    public function definition(): array
    {
        return [
            'sponsor_id' => Sponsor::factory(),
            'code' => strtoupper(fake()->unique()->bothify('PLN-####')),
            'name' => fake()->unique()->words(2, true).' Plan',
            'copay_pct' => null,
            'coverage_limit' => null,
            'covers_categories' => null,
            'description' => null,
            'display_order' => 0,
            'active' => true,
        ];
    }
}
