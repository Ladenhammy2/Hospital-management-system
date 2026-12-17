<?php

namespace Database\Factories;

use App\Models\Encounter;
use App\Models\LabOrder;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class LabOrderFactory extends Factory
{
    protected $model = LabOrder::class;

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
