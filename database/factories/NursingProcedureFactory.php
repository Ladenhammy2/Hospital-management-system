<?php

namespace Database\Factories;

use App\Models\NursingProcedure;
use App\Models\Visit;
use Illuminate\Database\Eloquent\Factories\Factory;

class NursingProcedureFactory extends Factory
{
    protected $model = NursingProcedure::class;

    public function definition(): array
    {
        return [
            'visit_id' => Visit::factory(),
            'kind' => fake()->randomElement(NursingProcedure::KINDS),
            'done_at' => now(),
        ];
    }
}
