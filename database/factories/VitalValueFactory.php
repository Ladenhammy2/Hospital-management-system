<?php

namespace Database\Factories;

use App\Models\VitalReading;
use App\Models\VitalSignType;
use App\Models\VitalValue;
use Illuminate\Database\Eloquent\Factories\Factory;

class VitalValueFactory extends Factory
{
    protected $model = VitalValue::class;

    public function definition(): array
    {
        return [
            'vital_reading_id' => VitalReading::factory(),
            'vital_sign_type_id' => VitalSignType::factory(),
            'value' => fake()->randomFloat(1, 30, 200),
        ];
    }
}
