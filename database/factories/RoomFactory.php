<?php

namespace Database\Factories;

use App\Models\Clinic;
use App\Models\Company;
use App\Models\Room;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Room> */
class RoomFactory extends Factory
{
    protected $model = Room::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('R-##??'),
            'name' => fake()->unique()->bothify('Room-##??'),
            'description' => null,
            'clinic_id' => Clinic::factory(),
            'room_type' => 'consultation',
            'location' => null,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
