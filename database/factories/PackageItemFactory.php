<?php

namespace Database\Factories;

use App\Models\Package;
use App\Models\PackageItem;
use App\Models\ServiceItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PackageItem> */
class PackageItemFactory extends Factory
{
    protected $model = PackageItem::class;

    public function definition(): array
    {
        return [
            'package_id' => Package::factory(),
            'service_item_id' => fn () => ServiceItem::create([
                'code' => strtoupper(fake()->unique()->bothify('SVC-####')),
                'name' => fake()->unique()->words(2, true),
            ])->id,
            'quantity' => 1,
        ];
    }
}
