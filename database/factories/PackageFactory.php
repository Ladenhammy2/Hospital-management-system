<?php

namespace Database\Factories;

use App\Models\Package;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Package> */
class PackageFactory extends Factory
{
    protected $model = Package::class;

    public function definition(): array
    {
        return [
            'code' => strtoupper(fake()->unique()->bothify('PKG-####')),
            'name' => fake()->unique()->words(2, true).' Bundle',
            'price' => null,
            'description' => null,
            'display_order' => 0,
            'active' => true,
        ];
    }
}
