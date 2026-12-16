<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Gender;
use App\Models\Location;
use App\Models\Patient;
use App\Models\PatientCategory;
use App\Models\RelationshipType;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Patient> */
class PatientFactory extends Factory
{
    public function definition(): array
    {
        $company = Company::factory();

        return [
            'company_id' => $company,
            'branch_id' => Branch::factory()->for($company),
            'mrn' => 'MRN-'.fake()->unique()->numerify('######'),
            'registered_at' => now(),
            'is_unidentified' => false,
            'title_id' => null,
            'first_name' => fake()->firstName(),
            'middle_name' => null,
            'last_name' => fake()->lastName(),
            'gender_id' => Gender::factory(),
            'dob' => fake()->dateTimeBetween('-70 years', '-1 year')->format('Y-m-d'),
            'dob_estimated' => false,
            'estimated_age_years' => null,
            'estimated_age_months' => null,
            'phone' => '+2119'.fake()->numerify('########'),
            'alt_phone' => null,
            'email' => null,
            'id_type_id' => null,
            'id_number' => null,
            'nationality_id' => null,
            'ethnic_group_id' => null,
            'religion_id' => null,
            'marital_status_id' => null,
            'occupation_id' => null,
            'education_level_id' => null,
            'language_id' => null,
            'location_id' => Location::factory(),
            'landmark' => null,
            'blood_group_id' => null,
            'patient_category_id' => PatientCategory::factory(),
            'referral_source_id' => null,
            'nok_name' => fake()->name(),
            'nok_relationship_id' => RelationshipType::factory(),
            'nok_phone' => '+2119'.fake()->numerify('########'),
            'photo_path' => null,
            'status' => 'active',
        ];
    }
}
