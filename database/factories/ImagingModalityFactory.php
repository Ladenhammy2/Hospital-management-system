<?php

namespace Database\Factories;

use App\Models\ImagingModality;
use Illuminate\Database\Eloquent\Factories\Factory;

class ImagingModalityFactory extends Factory
{
    protected $model = ImagingModality::class;

    public function definition(): array
    {
        return [
            'code' => 'MOD-'.fake()->unique()->numberBetween(1000, 99999999),
            'name' => ucwords(fake()->unique()->words(2, true)).' modality',
            'ionizing' => false,
            'active' => true,
        ];
    }
}
