<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
use App\Models\LabReagent;
use Illuminate\Database\Eloquent\Factories\Factory;

class LabReagentFactory extends Factory
{
    protected $model = LabReagent::class;

    public function definition(): array
    {
        return [
            'code' => strtoupper(fake()->unique()->bothify('RGT###')),
            'name' => 'Diluent '.fake()->unique()->word(),
            'active' => true,
            'company_id' => Company::factory(),
            'branch_id' => fn (array $a) => Branch::factory()->create(['company_id' => $a['company_id']])->id,
        ];
    }
}
