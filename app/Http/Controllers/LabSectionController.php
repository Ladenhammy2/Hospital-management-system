<?php

namespace App\Http\Controllers;

use App\Models\LabSection;

/** A6.2 — Lab Sections: the benches orders route to (hematology,
 *  biochemistry, microbiology…). Also the lab technologist's data
 *  scope key. Zero-extra thin master. */
class LabSectionController extends MasterController
{
    protected function modelClass(): string
    {
        return LabSection::class;
    }

    protected function component(): string
    {
        return 'LabSections';
    }

    protected function routeBase(): string
    {
        return 'masters.lab-sections';
    }

    protected function pageKey(): string
    {
        return 'A6.2';
    }

    protected function extraKeys(): array
    {
        return [];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Lab section',
            'title' => 'Test Categories / Sections',
            'description' => 'The lab benches — hematology, biochemistry, microbiology. Orders reach technologists by section.',
            'columns' => [],
            'fields' => [],
            'importColumns' => 'code, name, description, display_order, active, facilities',
        ];
    }
}
