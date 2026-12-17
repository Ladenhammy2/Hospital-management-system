<?php

namespace Database\Factories;

use App\Models\CertificateTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

class CertificateTemplateFactory extends Factory
{
    protected $model = CertificateTemplate::class;

    public function definition(): array
    {
        return [
            'code' => 'CT-'.fake()->unique()->numberBetween(1000, 99999999),
            'name' => ucwords(fake()->unique()->words(3, true)),
            'cert_type' => 'sick_leave',
            'body_template' => 'This is to certify that the above-named patient was examined at this facility.',
            'active' => true,
        ];
    }
}
