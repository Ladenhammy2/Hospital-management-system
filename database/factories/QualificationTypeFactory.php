<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\QualificationType;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<QualificationType> */
class QualificationTypeFactory extends Factory
{
    protected $model = QualificationType::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('QT-##??'),
            'name' => fake()->unique()->bothify('Qual-##??'),
            'description' => null,
            'level' => fake()->randomElement(QualificationType::LEVELS),
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
