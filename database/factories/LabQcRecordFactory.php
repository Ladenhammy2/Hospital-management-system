<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
use App\Models\LabQcRecord;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class LabQcRecordFactory extends Factory
{
    protected $model = LabQcRecord::class;

    public function definition(): array
    {
        return [
            'performed_at' => now(),
            'control_level' => 'Level 1',
            'observed_value' => '5.0',
            'passed' => true,
            'performed_by' => User::factory(),
            'status' => 'recorded',
            'company_id' => Company::factory(),
            'branch_id' => fn (array $a) => Branch::factory()->create(['company_id' => $a['company_id']])->id,
        ];
    }
}
