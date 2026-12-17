<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\UnitOfMeasure;
use Illuminate\Database\Eloquent\Factories\Factory;

class UnitOfMeasureFactory extends Factory
{
    protected $model = UnitOfMeasure::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => 'UOM-'.fake()->unique()->numberBetween(1000, 99999999),
            'name' => 'u-'.fake()->unique()->numberBetween(1000, 99999999),
            'active' => true,
        ];
    }
}
