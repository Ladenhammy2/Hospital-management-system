<?php

namespace Database\Factories;

use App\Models\DiagnosisCode;
use Illuminate\Database\Eloquent\Factories\Factory;

class DiagnosisCodeFactory extends Factory
{
    protected $model = DiagnosisCode::class;

    public function definition(): array
    {
        return [
            'code' => strtoupper(fake()->unique()->lexify('?##.#')),
            'name' => ucwords(fake()->unique()->words(3, true)),
            'active' => true,
            'notifiable' => false,
        ];
    }

    public function notifiable(): static
    {
        return $this->state(fn () => ['notifiable' => true]);
    }
}
