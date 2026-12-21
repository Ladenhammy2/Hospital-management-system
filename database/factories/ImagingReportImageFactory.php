<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
use App\Models\ImagingReport;
use App\Models\ImagingReportImage;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class ImagingReportImageFactory extends Factory
{
    protected $model = ImagingReportImage::class;

    public function definition(): array
    {
        return [
            'imaging_report_id' => ImagingReport::factory(),
            'path' => 'imaging/'.$this->faker->uuid.'.dcm',
            'original_name' => 'scan.dcm',
            'mime' => 'application/dicom',
            'size_bytes' => 1024,
            'uploaded_by' => User::factory(),
            'company_id' => Company::factory(),
            'branch_id' => fn (array $a) => Branch::factory()->create(['company_id' => $a['company_id']])->id,
        ];
    }
}
