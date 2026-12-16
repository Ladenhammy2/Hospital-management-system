<?php

namespace Database\Factories;

use App\Models\Clinic;
use App\Models\Company;
use App\Models\DoctorProfile;
use App\Models\DoctorSchedule;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<DoctorSchedule> */
class DoctorScheduleFactory extends Factory
{
    protected $model = DoctorSchedule::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('SCH-##??'),
            'name' => null, // derived on save
            'description' => null,
            'doctor_profile_id' => DoctorProfile::factory(),
            'day_of_week' => fake()->numberBetween(0, 6),
            'shift_definition_id' => null,
            'start_time' => '08:00',
            'end_time' => '14:00',
            'slot_length_minutes' => 30,
            'clinic_id' => Clinic::factory(),
            'room_id' => null,
            'valid_from' => null,
            'valid_to' => null,
            'skip_holidays' => true,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
