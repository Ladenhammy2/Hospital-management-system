<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\ShiftDefinition;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ShiftDefinition> */
class ShiftDefinitionFactory extends Factory
{
    protected $model = ShiftDefinition::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('SH-##??'),
            'name' => fake()->unique()->bothify('Shift-##??'),
            'description' => null,
            'start_time' => '08:00',
            'end_time' => '14:00',
            'break_minutes' => 30,
            'colour' => null,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
