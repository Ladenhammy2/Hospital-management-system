<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
use App\Models\LabAnalyzerMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

class LabAnalyzerMessageFactory extends Factory
{
    protected $model = LabAnalyzerMessage::class;

    public function definition(): array
    {
        return [
            'analyzer_name' => 'Sysmex XN-550',
            'direction' => 'inbound',
            'message_type' => 'result',
            'status' => 'received',
            'summary' => fake()->sentence(4),
            'occurred_at' => now(),
            'company_id' => Company::factory(),
            'branch_id' => fn (array $a) => Branch::factory()->create(['company_id' => $a['company_id']])->id,
        ];
    }
}
