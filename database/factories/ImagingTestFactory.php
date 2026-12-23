<?php

namespace Database\Factories;

use App\Models\ImagingTest;
use Illuminate\Database\Eloquent\Factories\Factory;

class ImagingTestFactory extends Factory
{
    protected $model = ImagingTest::class;

    public function definition(): array
    {
        return [
            'code' => 'IMG-'.fake()->unique()->numberBetween(1000, 99999999),
            'name' => ucwords(fake()->unique()->words(3, true)),
            'uses_contrast' => false,
            'duration_minutes' => fake()->randomElement([15, 30, 45, 60]),
            // Unpriced by default (the LabTestFactory convention) —
            // tests set explicit prices; an unpriced study's bill
            // self-settles at 0 so pipeline fixtures never gate.
            'price' => null,
            'active' => true,
        ];
    }
}
