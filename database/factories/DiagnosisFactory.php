<?php

namespace Database\Factories;

use App\Models\Diagnosis;
use App\Models\DiagnosisCode;
use App\Models\Encounter;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class DiagnosisFactory extends Factory
{
    protected $model = Diagnosis::class;

    public function definition(): array
    {
        return [
            'encounter_id' => Encounter::factory(),
            'diagnosis_code_id' => DiagnosisCode::factory(),
            'type' => 'provisional',
            'status' => 'active',
            'entered_by' => User::factory(),
        ];
    }
}
