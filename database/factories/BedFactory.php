<?php

namespace Database\Factories;

use App\Models\Bed;
use App\Models\Company;
use App\Models\Ward;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Bed> */
class BedFactory extends Factory
{
    protected $model = Bed::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('B-##??'),
            'name' => fake()->unique()->bothify('Bed-##??'),
            'description' => null,
            'ward_id' => Ward::factory(),
            'bed_category_id' => null,
            'status' => 'available',
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
