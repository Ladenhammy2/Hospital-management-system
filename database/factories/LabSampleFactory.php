<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
use App\Models\LabOrder;
use App\Models\LabSample;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class LabSampleFactory extends Factory
{
    protected $model = LabSample::class;

    public function definition(): array
    {
        return [
            'accession_number' => 'LAB-'.fake()->unique()->numerify('######'),
            'lab_order_id' => LabOrder::factory(),
            'status' => 'collected',
            'collected_by' => User::factory(),
            'collected_at' => now(),
            'company_id' => Company::factory(),
            'branch_id' => fn (array $a) => Branch::factory()->create(['company_id' => $a['company_id']])->id,
        ];
    }
}
