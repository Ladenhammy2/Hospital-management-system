<?php

namespace Database\Factories;

use App\Models\Encounter;
use App\Models\ImagingOrder;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class ImagingOrderFactory extends Factory
{
    protected $model = ImagingOrder::class;

    public function definition(): array
    {
        return [
            'encounter_id' => Encounter::factory(),
            'ordered_by' => User::factory(),
            'ordered_at' => now(),
            'status' => 'ordered',
            'priority' => 'routine',
        ];
    }
}
