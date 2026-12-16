<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Specialty;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Specialty> */
class SpecialtyFactory extends Factory
{
    protected $model = Specialty::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('SP-##??'),
            'name' => fake()->unique()->bothify('Spec-##??'),
            'description' => null,
            'level' => 'specialty',
            'parent_id' => null,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }

    /** A sub-specialty — chained under a same-company parent by default. */
    public function sub(): static
    {
        return $this->state(fn (array $attrs) => [
            'level' => 'sub_specialty',
            'parent_id' => Specialty::factory(),
        ]);
    }
}
