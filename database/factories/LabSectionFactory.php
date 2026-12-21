<?php

namespace Database\Factories;

use App\Models\LabSection;
use Illuminate\Database\Eloquent\Factories\Factory;

class LabSectionFactory extends Factory
{
    protected $model = LabSection::class;

    public function definition(): array
    {
        return [
            'code' => 'SEC-'.fake()->unique()->numberBetween(1000, 99999999),
            'name' => ucwords(fake()->unique()->words(2, true)),
            'active' => true,
        ];
    }
}
