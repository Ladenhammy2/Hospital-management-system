<?php

namespace Database\Factories;

use App\Models\Encounter;
use App\Models\Visit;
use Illuminate\Database\Eloquent\Factories\Factory;

class EncounterFactory extends Factory
{
    protected $model = Encounter::class;

    public function definition(): array
    {
        return [
            'visit_id' => Visit::factory(),
            'encounter_type' => 'outpatient',
            'started_at' => now(),
        ];
    }
}
