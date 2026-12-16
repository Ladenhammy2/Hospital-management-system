<?php

namespace Database\Factories;

use App\Models\BedCategory;
use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<BedCategory> */
class BedCategoryFactory extends Factory
{
    protected $model = BedCategory::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('BC-##??'),
            'name' => fake()->unique()->bothify('BedCat-##??'),
            'description' => null,
            'daily_rate' => fake()->randomFloat(2, 500, 20000),
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
