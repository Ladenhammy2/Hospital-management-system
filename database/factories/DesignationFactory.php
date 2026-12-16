<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Designation;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Designation> */
class DesignationFactory extends Factory
{
    protected $model = Designation::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('DES-##??'),
            'name' => fake()->unique()->bothify('Title-##??'),
            'description' => null,
            'category' => fake()->randomElement(Designation::CATEGORIES),
            'seniority' => null,
            'is_clinical' => false,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
