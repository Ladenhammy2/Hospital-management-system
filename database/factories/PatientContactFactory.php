<?php

namespace Database\Factories;

use App\Models\Patient;
use App\Models\PatientContact;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PatientContact> */
class PatientContactFactory extends Factory
{
    protected $model = PatientContact::class;

    public function definition(): array
    {
        return [
            'patient_id' => Patient::factory(),
            'name' => fake()->name(),
            'relationship_type_id' => null,
            'phone' => fake()->numerify('09########'),
            'alt_phone' => null,
            'email' => null,
            'address' => null,
            'is_primary' => false,
            'is_guardian' => false,
            'is_guarantor' => false,
        ];
    }
}
