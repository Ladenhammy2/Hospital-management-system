<?php

namespace Database\Factories;

use App\Models\Encounter;
use App\Models\ProcedureOrder;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class ProcedureOrderFactory extends Factory
{
    protected $model = ProcedureOrder::class;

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
