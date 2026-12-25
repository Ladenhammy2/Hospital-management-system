<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\DiscountType;
use Illuminate\Database\Eloquent\Factories\Factory;

class DiscountTypeFactory extends Factory
{
    protected $model = DiscountType::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => 'DSC-'.fake()->unique()->numberBetween(1000, 99999999),
            'name' => ucwords(fake()->unique()->words(2, true)),
            'active' => true,
        ];
    }
}
