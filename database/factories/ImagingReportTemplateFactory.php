<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\ImagingModality;
use App\Models\ImagingReportTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

class ImagingReportTemplateFactory extends Factory
{
    protected $model = ImagingReportTemplate::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => strtoupper($this->faker->unique()->lexify('tpl-????')),
            'name' => ucfirst($this->faker->unique()->words(2, true)).' template',
            'imaging_modality_id' => null,
            'technique_template' => 'Standard views obtained.',
            'findings_template' => 'No acute abnormality identified.',
            'impression_template' => 'Normal study.',
            'display_order' => 0,
            'active' => true,
        ];
    }

    public function forModality(ImagingModality $m): static
    {
        return $this->state(['imaging_modality_id' => $m->id]);
    }
}
