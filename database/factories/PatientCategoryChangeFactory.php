<?php

namespace Database\Factories;

use App\Models\Patient;
use App\Models\PatientCategoryChange;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PatientCategoryChange> */
class PatientCategoryChangeFactory extends Factory
{
    protected $model = PatientCategoryChange::class;

    public function definition(): array
    {
        return [
            'patient_id' => Patient::factory(),
            'from_category_id' => null,
            'to_category_id' => null,
            'reason' => fake()->sentence(4),
            'status' => 'applied',
        ];
    }
}
