<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Designation;
use App\Models\DoctorProfile;
use App\Models\Specialty;
use App\Models\Staff;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<DoctorProfile> */
class DoctorProfileFactory extends Factory
{
    protected $model = DoctorProfile::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('DOC-##??'),
            'name' => 'Dr. '.fake()->name(),
            'description' => null,
            // Clinical staff: the profile gates on designation.is_clinical.
            'staff_id' => Staff::factory()
                ->for(Designation::factory()->state(['is_clinical' => true])),
            'specialty_id' => Specialty::factory(),
            'sub_specialty_id' => null,
            'council_id' => null,
            'registration_number' => fake()->unique()->numerify('REG-#####'),
            'consultation_fee' => fake()->randomFloat(2, 500, 5000),
            'clinic_id' => null,
            'room_id' => null,
            'can_order' => true,
            'can_prescribe' => true,
            'has_admitting_rights' => false,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
