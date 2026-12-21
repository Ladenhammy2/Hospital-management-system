<?php

namespace Database\Factories;

use App\Models\Patient;
use App\Models\PatientCondition;
use Illuminate\Database\Eloquent\Factories\Factory;

class PatientConditionFactory extends Factory
{
    protected $model = PatientCondition::class;

    public function definition(): array
    {
        return [
            'patient_id' => Patient::factory(),
            'name' => fake()->randomElement(['Hypertension', 'Diabetes mellitus', 'Asthma', 'Epilepsy']),
            'status' => 'active',
        ];
    }
}
