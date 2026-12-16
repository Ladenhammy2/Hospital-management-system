<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Referrer;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Referrer> */
class ReferrerFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('RF-##??'),
            'name' => fake()->unique()->bothify('Referrer-##??'),
            'type' => 'facility',
            'facility_level' => 'hospital',
            'location_id' => null,
            'phone' => null,
            'email' => null,
            'contact_person' => null,
            'moh_code' => null,
            'specialty' => null,
            'parent_id' => null,
            'description' => null,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
