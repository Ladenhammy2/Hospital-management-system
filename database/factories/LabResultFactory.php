<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
use App\Models\LabOrderItem;
use App\Models\LabResult;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class LabResultFactory extends Factory
{
    protected $model = LabResult::class;

    public function definition(): array
    {
        return [
            'lab_order_item_id' => LabOrderItem::factory(),
            'version' => 1,
            'status' => 'preliminary',
            'entered_by' => User::factory(),
            'entered_at' => now(),
            'company_id' => Company::factory(),
            'branch_id' => fn (array $a) => Branch::factory()->create(['company_id' => $a['company_id']])->id,
        ];
    }
}
