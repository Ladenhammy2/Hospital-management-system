<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\SpecimenContainer;
use Illuminate\Database\Eloquent\Factories\Factory;

class SpecimenContainerFactory extends Factory
{
    protected $model = SpecimenContainer::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => 'CON-'.fake()->unique()->numberBetween(1000, 99999999),
            'name' => ucwords(fake()->unique()->words(2, true)),
            'colour' => fake()->colorName(),
            'active' => true,
        ];
    }
}
