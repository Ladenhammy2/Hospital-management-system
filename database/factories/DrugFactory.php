<?php

namespace Database\Factories;

use App\Models\DosageForm;
use App\Models\Drug;
use Illuminate\Database\Eloquent\Factories\Factory;

class DrugFactory extends Factory
{
    protected $model = Drug::class;

    public function definition(): array
    {
        return [
            'code' => 'DRG-'.fake()->unique()->numberBetween(1000, 99999999),
            'name' => ucwords(fake()->unique()->words(2, true)),
            'dosage_form_id' => null,
            'strength' => fake()->randomElement(['250mg', '500mg', '1g']),
            'controlled' => false,
            'pregnancy_caution' => false,
            'active' => true,
        ];
    }

    public function controlled(): static
    {
        return $this->state(fn () => ['controlled' => true]);
    }

    public function pregnancyCaution(): static
    {
        return $this->state(fn () => ['pregnancy_caution' => true]);
    }

    public function withForm(): static
    {
        return $this->state(fn () => ['dosage_form_id' => DosageForm::factory()]);
    }
}
