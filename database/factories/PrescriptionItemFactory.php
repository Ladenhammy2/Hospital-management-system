<?php

namespace Database\Factories;

use App\Models\AdministrationRoute;
use App\Models\Drug;
use App\Models\Frequency;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use Illuminate\Database\Eloquent\Factories\Factory;

class PrescriptionItemFactory extends Factory
{
    protected $model = PrescriptionItem::class;

    public function definition(): array
    {
        return [
            'prescription_id' => Prescription::factory(),
            'drug_id' => Drug::factory(),
            'dose_amount' => 500,
            'dose_unit' => 'mg',
            'frequency_id' => Frequency::factory(),
            'duration_days' => 5,
            'quantity' => 10,
            'quantity_unit' => 'tab',
            'route_id' => AdministrationRoute::factory(),
        ];
    }
}
