<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Ward;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Ward> */
class WardFactory extends Factory
{
    protected $model = Ward::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('W-##??'),
            'name' => fake()->unique()->bothify('Ward-##??'),
            'description' => null,
            'department_id' => null,
            'bed_category_id' => null,
            'location' => null,
            'phone_extension' => null,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
