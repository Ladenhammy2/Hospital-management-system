<?php

namespace Database\Factories;

use App\Models\Allergen;
use App\Models\Patient;
use App\Models\PatientAllergy;
use Illuminate\Database\Eloquent\Factories\Factory;

class PatientAllergyFactory extends Factory
{
    protected $model = PatientAllergy::class;

    public function definition(): array
    {
        return [
            'patient_id' => Patient::factory(),
            'allergen_id' => Allergen::factory(),
            'reaction' => fake()->randomElement(['rash', 'hives', 'swelling', 'anaphylaxis']),
            'status' => 'active',
        ];
    }
}
