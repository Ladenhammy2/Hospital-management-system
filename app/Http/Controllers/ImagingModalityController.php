<?php

namespace App\Http\Controllers;

use App\Models\ImagingModality;

/** A7.1 — Imaging Modalities (X-ray, ultrasound, CT, MRI…). `ionizing`
 *  is the safety field: ionizing studies flag pregnant patients at
 *  order time. */
class ImagingModalityController extends MasterController
{
    protected function modelClass(): string
    {
        return ImagingModality::class;
    }

    protected function component(): string
    {
        return 'ImagingModalities';
    }

    protected function routeBase(): string
    {
        return 'masters.imaging-modalities';
    }

    protected function pageKey(): string
    {
        return 'A7.1';
    }

    protected function extraKeys(): array
    {
        return ['ionizing'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return ['ionizing' => ['boolean']];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Modality',
            'title' => 'Imaging Modalities',
            'description' => 'X-ray, ultrasound, CT, MRI — ionizing classes flag pregnant patients at ordering.',
            'columns' => [
                ['key' => 'ionizing', 'header' => 'Ionizing', 'type' => 'boolean'],
            ],
            'fields' => [
                ['name' => 'ionizing', 'label' => 'Ionizing radiation', 'type' => 'checkbox',
                    'hint' => 'X-ray, CT, fluoroscopy, mammography — pregnancy check applies'],
            ],
            'importColumns' => 'code, name, description, display_order, active, ionizing, facilities',
        ];
    }
}
