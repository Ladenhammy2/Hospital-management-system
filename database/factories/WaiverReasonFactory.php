<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\WaiverReason;
use Illuminate\Database\Eloquent\Factories\Factory;

class WaiverReasonFactory extends Factory
{
    protected $model = WaiverReason::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => 'WVR-'.fake()->unique()->numberBetween(1000, 99999999),
            'name' => ucwords(fake()->unique()->words(2, true)),
            'requires_approval' => true,
            'active' => true,
        ];
    }
}
