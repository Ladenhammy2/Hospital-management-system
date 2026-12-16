<?php

namespace Database\Factories;

use App\Models\Visit;
use App\Models\VitalReading;
use Illuminate\Database\Eloquent\Factories\Factory;

class VitalReadingFactory extends Factory
{
    protected $model = VitalReading::class;

    public function definition(): array
    {
        return [
            'visit_id' => Visit::factory(),
            'taken_at' => now(),
            'note' => null,
        ];
    }
}
