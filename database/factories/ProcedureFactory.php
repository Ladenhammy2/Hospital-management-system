<?php

namespace Database\Factories;

use App\Models\Procedure;
use Illuminate\Database\Eloquent\Factories\Factory;

class ProcedureFactory extends Factory
{
    protected $model = Procedure::class;

    public function definition(): array
    {
        return [
            'code' => 'PRC-'.fake()->unique()->numberBetween(1000, 99999999),
            'name' => ucwords(fake()->unique()->words(3, true)),
            'category' => fake()->randomElement(Procedure::CATEGORIES),
            'theatre_required' => false,
            'consent_required' => false,
            'duration_minutes' => fake()->randomElement([15, 30, 45, 60]),
            'price' => fake()->randomElement([5000, 20000, 50000]),
            'active' => true,
        ];
    }
}
