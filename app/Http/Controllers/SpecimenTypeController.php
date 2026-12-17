<?php

namespace App\Http\Controllers;

use App\Models\SpecimenType;

/** A6.7 — Specimen / Sample Types: what phlebotomy draws (whole blood,
 *  serum, urine, stool, swabs…). Zero-extra thin master. */
class SpecimenTypeController extends MasterController
{
    protected function modelClass(): string
    {
        return SpecimenType::class;
    }

    protected function component(): string
    {
        return 'SpecimenTypes';
    }

    protected function routeBase(): string
    {
        return 'masters.specimen-types';
    }

    protected function pageKey(): string
    {
        return 'A6.7';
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
            'singular' => 'Specimen type',
            'title' => 'Specimen / Sample Types',
            'description' => 'What phlebotomy collects for a test — blood, urine, stool, swabs, fluids.',
            'columns' => [],
            'fields' => [],
            'importColumns' => 'code, name, description, display_order, active, facilities',
        ];
    }
}
