<?php

namespace Database\Factories;

use App\Models\Encounter;
use App\Models\Prescription;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class PrescriptionFactory extends Factory
{
    protected $model = Prescription::class;

    public function definition(): array
    {
        return [
            'encounter_id' => Encounter::factory(),
            'prescriber_id' => User::factory(),
            'status' => 'draft',
        ];
    }

    public function signed(): static
    {
        return $this->state(fn () => [
            'status' => 'signed',
            'signed_by' => User::factory(),
            'signed_at' => now(),
        ]);
    }
}
