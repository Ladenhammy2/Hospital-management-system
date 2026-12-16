<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Store;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Store> */
class StoreFactory extends Factory
{
    protected $model = Store::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => fake()->unique()->bothify('S-##??'),
            'name' => fake()->unique()->bothify('Store-##??'),
            'description' => null,
            'store_type' => fake()->randomElement(Store::TYPES),
            'parent_id' => null,
            'department_id' => null,
            'location' => null,
            'phone_extension' => null,
            'display_order' => fake()->numberBetween(1, 99),
            'active' => true,
        ];
    }
}
