<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Department;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Department> */
class DepartmentFactory extends Factory
{
    protected $model = Department::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('D-##??'),
            'name' => fake()->unique()->bothify('Dept-##??'),
            'description' => null,
            'department_type' => fake()->randomElement(Department::TYPES),
            'serves_opd' => true,
            'serves_ipd' => false,
            'parent_id' => null,
            'phone_extension' => null,
            'location' => null,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
