<?php

namespace Database\Factories;

use App\Models\SpecimenType;
use Illuminate\Database\Eloquent\Factories\Factory;

class SpecimenTypeFactory extends Factory
{
    protected $model = SpecimenType::class;

    public function definition(): array
    {
        return [
            'code' => 'SPC-'.fake()->unique()->numberBetween(1000, 99999999),
            'name' => ucwords(fake()->unique()->words(2, true)),
            'active' => true,
        ];
    }
}
