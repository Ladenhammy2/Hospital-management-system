<?php

namespace Database\Factories;

use App\Models\ReferralReason;
use Illuminate\Database\Eloquent\Factories\Factory;

class ReferralReasonFactory extends Factory
{
    protected $model = ReferralReason::class;

    public function definition(): array
    {
        return [
            'code' => 'RR-'.fake()->unique()->numberBetween(1000, 99999999),
            'name' => ucwords(fake()->unique()->words(3, true)),
            'active' => true,
        ];
    }
}
