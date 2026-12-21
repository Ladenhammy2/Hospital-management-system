<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
use App\Models\LabResult;
use App\Models\LabResultValue;
use App\Models\LabTestParameter;
use Illuminate\Database\Eloquent\Factories\Factory;

class LabResultValueFactory extends Factory
{
    protected $model = LabResultValue::class;

    public function definition(): array
    {
        return [
            'lab_result_id' => LabResult::factory(),
            'lab_test_parameter_id' => LabTestParameter::factory(),
            'value' => fake()->numerify('##.#'),
            'value_numeric' => fake()->randomFloat(2, 1, 20),
            'flag' => 'normal',
            'company_id' => Company::factory(),
            'branch_id' => fn (array $a) => Branch::factory()->create(['company_id' => $a['company_id']])->id,
        ];
    }
}
