<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Designation;
use App\Models\Staff;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Staff> */
class StaffFactory extends Factory
{
    protected $model = Staff::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('EMP-####'),
            'name' => fake()->name(),
            'description' => null,
            'designation_id' => Designation::factory(),
            'department_id' => null,
            'gender_id' => null,
            'employment_type' => 'permanent',
            'employment_status' => 'active',
            'date_joined' => null,
            'phone' => null,
            'email' => null,
            'id_number' => null,
            'license_no' => null,
            'user_id' => null,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
