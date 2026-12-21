<?php

namespace Database\Factories;

use App\Models\DosageForm;
use Illuminate\Database\Eloquent\Factories\Factory;

class DosageFormFactory extends Factory
{
    protected $model = DosageForm::class;

    public function definition(): array
    {
        return [
            'code' => fake()->unique()->lexify('FORM-##'),
            'name' => ucwords(fake()->unique()->words(2, true)),
            'active' => true,
        ];
    }
}
