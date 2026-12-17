<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\ReactionSeverity;
use Illuminate\Database\Eloquent\Factories\Factory;

class ReactionSeverityFactory extends Factory
{
    protected $model = ReactionSeverity::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('SEV-##'),
            'name' => fake()->unique()->word(),
            'active' => true,
        ];
    }
}
