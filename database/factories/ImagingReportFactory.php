<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
use App\Models\ImagingOrderItem;
use App\Models\ImagingReport;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class ImagingReportFactory extends Factory
{
    protected $model = ImagingReport::class;

    public function definition(): array
    {
        return [
            'imaging_order_item_id' => ImagingOrderItem::factory(),
            'version' => 1,
            'status' => 'draft',
            'reported_by' => User::factory(),
            'reported_at' => now(),
            'company_id' => Company::factory(),
            'branch_id' => fn (array $a) => Branch::factory()->create(['company_id' => $a['company_id']])->id,
        ];
    }
}
