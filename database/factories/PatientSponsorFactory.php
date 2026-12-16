<?php

namespace Database\Factories;

use App\Models\Patient;
use App\Models\PatientSponsor;
use App\Models\Sponsor;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PatientSponsor> */
class PatientSponsorFactory extends Factory
{
    protected $model = PatientSponsor::class;

    public function definition(): array
    {
        return [
            'patient_id' => Patient::factory(),
            'sponsor_id' => Sponsor::factory(),
            'member_no' => fake()->bothify('MB-######'),
            'policy_no' => null,
            'valid_from' => null,
            'valid_to' => null,
            'coverage_limit' => null,
            'is_primary' => false,
            'notes' => null,
        ];
    }
}
