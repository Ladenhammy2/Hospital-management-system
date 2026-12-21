<?php

namespace Database\Factories;

use App\Models\Allergen;
use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

class AllergenFactory extends Factory
{
    protected $model = Allergen::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('ALG-###'),
            'name' => fake()->unique()->words(2, true),
            'category' => 'drug',
            'active' => true,
        ];
    }
}
