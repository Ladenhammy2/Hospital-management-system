<?php

namespace Database\Factories;

use App\Models\Clinic;
use App\Models\Company;
use App\Models\Department;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Clinic> */
class ClinicFactory extends Factory
{
    protected $model = Clinic::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('C-##??'),
            'name' => fake()->unique()->bothify('Clinic-##??'),
            'description' => null,
            'department_id' => Department::factory(),
            'is_bookable' => true,
            'location' => null,
            'phone_extension' => null,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
