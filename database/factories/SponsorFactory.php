<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Sponsor;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Sponsor> */
class SponsorFactory extends Factory
{
    protected $model = Sponsor::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('SP-##??'),
            'name' => fake()->unique()->bothify('Sponsor-##??'),
            'sponsor_type' => fake()->randomElement(Sponsor::TYPES),
            'contact_person' => null,
            'contact_phone' => null,
            'contact_email' => null,
            'default_price_list_id' => null,
            'description' => null,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
