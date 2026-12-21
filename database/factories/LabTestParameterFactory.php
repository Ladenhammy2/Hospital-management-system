<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\LabTestParameter;
use Illuminate\Database\Eloquent\Factories\Factory;

class LabTestParameterFactory extends Factory
{
    protected $model = LabTestParameter::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => 'PRM-'.fake()->unique()->numberBetween(1000, 99999999),
            'name' => ucwords(fake()->unique()->words(2, true)),
            'value_type' => 'numeric',
            'active' => true,
        ];
    }
}
