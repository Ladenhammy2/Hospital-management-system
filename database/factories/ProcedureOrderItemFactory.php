<?php

namespace Database\Factories;

use App\Models\Procedure;
use App\Models\ProcedureOrder;
use App\Models\ProcedureOrderItem;
use Illuminate\Database\Eloquent\Factories\Factory;

class ProcedureOrderItemFactory extends Factory
{
    protected $model = ProcedureOrderItem::class;

    public function definition(): array
    {
        return [
            'procedure_order_id' => ProcedureOrder::factory(),
            'procedure_id' => Procedure::factory(),
            'status' => 'ordered',
        ];
    }
}
