<?php

namespace Database\Factories;

use App\Models\NursingNote;
use App\Models\Visit;
use Illuminate\Database\Eloquent\Factories\Factory;

class NursingNoteFactory extends Factory
{
    protected $model = NursingNote::class;

    public function definition(): array
    {
        return [
            'visit_id' => Visit::factory(),
            'category' => fake()->randomElement(NursingNote::CATEGORIES),
            'note' => fake()->sentence(),
        ];
    }
}
