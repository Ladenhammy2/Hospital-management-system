<?php

namespace Database\Factories;

use App\Models\FollowUp;
use Illuminate\Database\Eloquent\Factories\Factory;

class FollowUpFactory extends Factory
{
    protected $model = FollowUp::class;

    public function definition(): array
    {
        return [
            'fol_number' => 'FUP-'.fake()->unique()->numberBetween(1000, 99999999),
            'review_date' => fake()->dateTimeBetween('+1 day', '+90 days')->format('Y-m-d'),
            'reason' => fake()->randomElement(['Wound check', 'BP review', 'Lab results review', 'Post-procedure review']),
            'status' => 'planned',
        ];
    }
}
