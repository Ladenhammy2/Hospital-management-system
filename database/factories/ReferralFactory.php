<?php

namespace Database\Factories;

use App\Models\Patient;
use App\Models\Referral;
use Illuminate\Database\Eloquent\Factories\Factory;

class ReferralFactory extends Factory
{
    protected $model = Referral::class;

    public function definition(): array
    {
        return [
            'referral_number' => 'REF-'.fake()->unique()->numerify('######'),
            'direction' => 'out',
            'patient_id' => Patient::factory(),
            'facility_name' => fake()->company().' Hospital',
            'urgency' => 'routine',
            'reason' => fake()->sentence(),
            'status' => 'draft',
        ];
    }
}
