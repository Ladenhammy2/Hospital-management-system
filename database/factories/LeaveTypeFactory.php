<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\LeaveType;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<LeaveType> */
class LeaveTypeFactory extends Factory
{
    protected $model = LeaveType::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('LT-##??'),
            'name' => fake()->unique()->bothify('Leave-##??'),
            'description' => null,
            'is_paid' => true,
            'annual_entitlement_days' => fake()->numberBetween(7, 30),
            'max_consecutive_days' => null,
            'allow_carry_forward' => false,
            'requires_approval' => true,
            'requires_document' => false,
            'gender_id' => null,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
