<?php

namespace Database\Factories;

use App\Models\AdministrationRoute;
use Illuminate\Database\Eloquent\Factories\Factory;

class AdministrationRouteFactory extends Factory
{
    protected $model = AdministrationRoute::class;

    public function definition(): array
    {
        return [
            'code' => strtoupper(fake()->unique()->lexify('??')),
            'name' => ucwords(fake()->unique()->words(2, true)),
            'active' => true,
        ];
    }
}
