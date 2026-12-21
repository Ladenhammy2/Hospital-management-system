<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\LabTest;
use Illuminate\Database\Eloquent\Factories\Factory;

class LabTestFactory extends Factory
{
    protected $model = LabTest::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => 'TST-'.fake()->unique()->numberBetween(1000, 99999999),
            'name' => ucwords(fake()->unique()->words(3, true)),
            'turnaround_hours' => fake()->randomElement([1, 2, 4, 24]),
            'fasting_required' => false,
            'active' => true,
        ];
    }
}
