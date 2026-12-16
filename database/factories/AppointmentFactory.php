<?php

namespace Database\Factories;

use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Clinic;
use App\Models\Company;
use App\Models\DoctorProfile;
use App\Models\Patient;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Appointment> */
class AppointmentFactory extends Factory
{
    protected $model = Appointment::class;

    public function definition(): array
    {
        $company = Company::factory();
        $date = now()->addDay()->toDateString();

        return [
            'company_id' => $company,
            'branch_id' => Branch::factory()->for($company),
            'appointment_number' => fake()->unique()->bothify('APT-######'),
            'patient_id' => Patient::factory(),
            'doctor_profile_id' => DoctorProfile::factory(),
            'doctor_schedule_id' => null,
            'clinic_id' => Clinic::factory(),
            'room_id' => null,
            'appointment_date' => $date,
            'start_time' => '08:00',
            'end_time' => '08:30',
            'slot_key' => null,
            'status' => 'scheduled',
            'source' => 'reception',
            'visit_type' => 'OPD',
            'consultation_fee' => 1500,
            'reason' => null,
            'booked_by' => null,
            'reschedule_count' => 0,
        ];
    }

    public function status(string $status): static
    {
        return $this->state(fn () => match ($status) {
            'checked_in' => ['status' => 'checked_in', 'checked_in_at' => now()],
            'in_consultation' => ['status' => 'in_consultation', 'checked_in_at' => now()],
            'completed' => ['status' => 'completed', 'checked_in_at' => now(), 'completed_at' => now()],
            'cancelled' => ['status' => 'cancelled', 'cancelled_at' => now(), 'slot_key' => null],
            'no_show' => ['status' => 'no_show', 'no_show_at' => now()],
            default => ['status' => 'scheduled'],
        });
    }
}
