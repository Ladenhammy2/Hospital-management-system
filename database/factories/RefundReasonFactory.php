<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\RefundReason;
use Illuminate\Database\Eloquent\Factories\Factory;

class RefundReasonFactory extends Factory
{
    protected $model = RefundReason::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => 'RFD-'.fake()->unique()->numberBetween(1000, 99999999),
            'name' => ucwords(fake()->unique()->words(2, true)),
            'active' => true,
        ];
    }
}
