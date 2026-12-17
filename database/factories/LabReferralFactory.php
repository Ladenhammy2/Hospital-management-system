<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
use App\Models\LabOrderItem;
use App\Models\LabReferral;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class LabReferralFactory extends Factory
{
    protected $model = LabReferral::class;

    public function definition(): array
    {
        return [
            'lab_order_item_id' => LabOrderItem::factory(),
            'referred_to' => 'Muhimbili Reference Lab',
            'sent_by' => User::factory(),
            'sent_at' => now(),
            'status' => 'sent',
            'company_id' => Company::factory(),
            'branch_id' => fn (array $a) => Branch::factory()->create(['company_id' => $a['company_id']])->id,
        ];
    }
}
