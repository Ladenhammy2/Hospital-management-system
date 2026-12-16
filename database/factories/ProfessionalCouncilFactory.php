<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\ProfessionalCouncil;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ProfessionalCouncil> */
class ProfessionalCouncilFactory extends Factory
{
    protected $model = ProfessionalCouncil::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('PC-##??'),
            'name' => fake()->unique()->bothify('Council-##??'),
            'description' => null,
            'profession' => fake()->randomElement(ProfessionalCouncil::PROFESSIONS),
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
