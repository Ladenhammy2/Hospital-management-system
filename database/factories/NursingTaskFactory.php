<?php

namespace Database\Factories;

use App\Models\NursingTask;
use App\Models\Visit;
use Illuminate\Database\Eloquent\Factories\Factory;

class NursingTaskFactory extends Factory
{
    protected $model = NursingTask::class;

    public function definition(): array
    {
        return [
            'visit_id' => Visit::factory(),
            'task' => fake()->sentence(4),
            'status' => 'pending',
        ];
    }
}
