<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
use App\Models\DoctorProfile;
use App\Models\Patient;
use App\Models\Visit;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Visit> */
class VisitFactory extends Factory
{
    protected $model = Visit::class;

    public function definition(): array
    {
        $company = Company::factory();
        $patient = Patient::factory();

        return [
            'company_id' => $company,
            'branch_id' => Branch::factory()->for($company),
            'visit_number' => fake()->unique()->bothify('VIS-######'),
            'patient_id' => $patient,
            'appointment_id' => null,
            'doctor_profile_id' => DoctorProfile::factory(),
            'visit_type' => 'walk_in',
            'status' => 'waiting_triage',
            'check_in_notes' => null,
            'open_key' => fn (array $attrs) => $attrs['patient_id'],
            'arrived_at' => now(),
        ];
    }

    public function status(string $status): static
    {
        $terminal = in_array($status, ['completed', 'cancelled'], true);

        return $this->state(fn (array $attrs) => array_merge(
            ['status' => $status, 'open_key' => $terminal ? null : $attrs['patient_id']],
            $status === 'completed' ? ['completed_at' => now()] : [],
            $status === 'cancelled' ? ['cancelled_at' => now(), 'cancellation_reason' => 'test'] : [],
        ));
    }
}
