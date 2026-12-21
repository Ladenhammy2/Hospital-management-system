<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\RejectionReason;
use Illuminate\Database\Eloquent\Factories\Factory;

class RejectionReasonFactory extends Factory
{
    protected $model = RejectionReason::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => 'REJ-'.fake()->unique()->numberBetween(1000, 99999999),
            'name' => ucwords(fake()->unique()->words(2, true)),
            'active' => true,
        ];
    }
}
