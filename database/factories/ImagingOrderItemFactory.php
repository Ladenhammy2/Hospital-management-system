<?php

namespace Database\Factories;

use App\Models\ImagingOrder;
use App\Models\ImagingOrderItem;
use App\Models\ImagingTest;
use Illuminate\Database\Eloquent\Factories\Factory;

class ImagingOrderItemFactory extends Factory
{
    protected $model = ImagingOrderItem::class;

    public function definition(): array
    {
        return [
            'imaging_order_id' => ImagingOrder::factory(),
            'imaging_test_id' => ImagingTest::factory(),
            'status' => 'ordered',
        ];
    }
}
