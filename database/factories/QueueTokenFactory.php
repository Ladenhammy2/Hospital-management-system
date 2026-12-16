<?php

namespace Database\Factories;

use App\Models\QueueToken;
use App\Models\Visit;
use Illuminate\Database\Eloquent\Factories\Factory;

class QueueTokenFactory extends Factory
{
    protected $model = QueueToken::class;

    public function definition(): array
    {
        return [
            'visit_id' => Visit::factory(),
            'service_point' => 'triage',
            'token_number' => fake()->unique()->numberBetween(100, 999),
            'queue_date' => now()->toDateString(),
            'status' => 'waiting',
        ];
    }
}
