<?php

namespace Database\Factories;

use App\Models\CashierCounter;
use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

class CashierCounterFactory extends Factory
{
    protected $model = CashierCounter::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => 'CNT-'.fake()->unique()->numberBetween(1000, 99999999),
            'name' => ucwords(fake()->unique()->words(2, true)),
            'active' => true,
        ];
    }
}
