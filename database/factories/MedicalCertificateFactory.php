<?php

namespace Database\Factories;

use App\Models\MedicalCertificate;
use Illuminate\Database\Eloquent\Factories\Factory;

class MedicalCertificateFactory extends Factory
{
    protected $model = MedicalCertificate::class;

    public function definition(): array
    {
        return [
            'cert_number' => 'CERT-'.fake()->unique()->numberBetween(1000, 99999999),
            'cert_type' => 'sick_leave',
            'title' => 'Sick Leave Certificate',
            'body' => 'This is to certify that the above-named patient was examined at this facility and is unfit for duty.',
            'status' => 'issued',
        ];
    }
}
