<?php

namespace Database\Factories;

use App\Models\CollectionMethod;
use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

class CollectionMethodFactory extends Factory
{
    protected $model = CollectionMethod::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => 'CLM-'.fake()->unique()->numberBetween(1000, 99999999),
            'name' => ucwords(fake()->unique()->words(2, true)),
            'active' => true,
        ];
    }
}
