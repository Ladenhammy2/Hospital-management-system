<?php

namespace App\Http\Controllers;

use App\Models\SpecimenContainer;

/** A6.8 — Specimen Containers / Tube Types: what a draw lands in.
 *  `colour` prints on the collection label so the right tube is
 *  picked at the bedside (C-1). */
class SpecimenContainerController extends MasterController
{
    protected function modelClass(): string
    {
        return SpecimenContainer::class;
    }

    protected function component(): string
    {
        return 'SpecimenContainers';
    }

    protected function routeBase(): string
    {
        return 'masters.specimen-containers';
    }

    protected function pageKey(): string
    {
        return 'A6.8';
    }

    protected function extraKeys(): array
    {
        return ['colour'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return ['colour' => ['nullable', 'string', 'max:30']];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Specimen container',
            'title' => 'Specimen Containers / Tubes',
            'description' => 'The tube or container a specimen is collected into — colour prints on the collection label.',
            'columns' => [
                ['key' => 'colour', 'header' => 'Colour'],
            ],
            'fields' => [
                ['name' => 'colour', 'label' => 'Tube colour', 'type' => 'text', 'span' => 'half',
                    'hint' => 'e.g. lavender, gold, grey — shown on the collection label'],
            ],
            'importColumns' => 'code, name, description, display_order, active, colour, facilities',
        ];
    }
}
