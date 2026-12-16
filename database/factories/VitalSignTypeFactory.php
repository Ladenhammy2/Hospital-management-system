<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\VitalSignType;
use Illuminate\Database\Eloquent\Factories\Factory;

class VitalSignTypeFactory extends Factory
{
    protected $model = VitalSignType::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('vt-##??'),
            'name' => fake()->unique()->bothify('Vital-##??'),
            'unit' => fake()->randomElement(['bpm', 'kg', 'mmHg', '%']),
            'value_kind' => 'number',
            'normal_min' => null,
            'normal_max' => null,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }

    public function bp(): static
    {
        return $this->state(fn () => ['value_kind' => 'bp', 'unit' => 'mmHg']);
    }

    public function text(): static
    {
        return $this->state(fn () => ['value_kind' => 'text', 'unit' => null]);
    }
}
