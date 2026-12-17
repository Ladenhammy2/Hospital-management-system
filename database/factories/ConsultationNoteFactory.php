<?php

namespace Database\Factories;

use App\Models\ConsultationNote;
use App\Models\Encounter;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class ConsultationNoteFactory extends Factory
{
    protected $model = ConsultationNote::class;

    public function definition(): array
    {
        return [
            'encounter_id' => Encounter::factory(),
            'author_id' => User::factory(),
            'chief_complaint' => fake()->sentence(),
            'examination' => fake()->sentence(),
            'assessment' => fake()->sentence(),
            'plan' => fake()->sentence(),
            'status' => 'draft',
        ];
    }

    public function final(): static
    {
        return $this->state(fn () => [
            'status' => 'final',
            'signed_by' => User::factory(),
            'signed_at' => now(),
        ]);
    }
}
