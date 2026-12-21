<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\LabReferenceRange;
use App\Models\LabTestParameter;
use Illuminate\Database\Eloquent\Factories\Factory;

class LabReferenceRangeFactory extends Factory
{
    protected $model = LabReferenceRange::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => 'RNG-'.fake()->unique()->numberBetween(1000, 99999999),
            'name' => 'RNG-'.fake()->unique()->numberBetween(1000, 99999999),
            'lab_test_parameter_id' => LabTestParameter::factory(),
            'low' => fake()->randomFloat(2, 1, 10),
            'high' => fake()->randomFloat(2, 11, 50),
            'active' => true,
        ];
    }
}
