<?php

namespace Database\Factories;

use App\Models\Patient;
use App\Models\PatientDocument;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PatientDocument> */
class PatientDocumentFactory extends Factory
{
    protected $model = PatientDocument::class;

    public function definition(): array
    {
        return [
            'patient_id' => Patient::factory(),
            'doc_type' => 'other',
            'title' => fake()->sentence(3),
            'notes' => null,
            'path' => 'patient-documents/'.fake()->sha1().'.pdf',
            'original_name' => 'scan.pdf',
            'mime' => 'application/pdf',
            'size' => fake()->numberBetween(10_000, 500_000),
        ];
    }
}
