<?php

namespace App\Http\Controllers;

use App\Models\DrugClass;

/** A8.5 — Drug Classes master: therapeutic groups (antibiotic,
 *  NSAID, antihypertensive…). Shared CRUD lives in MasterController. */
class DrugClassController extends MasterController
{
    protected function modelClass(): string
    {
        return DrugClass::class;
    }

    protected function component(): string
    {
        return 'DrugClasses';
    }

    protected function routeBase(): string
    {
        return 'masters.drug-classes';
    }

    protected function pageKey(): string
    {
        return 'A8.5';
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
            'singular' => 'Drug class',
            'title' => 'Drug Classes / Therapeutic Groups',
            'description' => 'Therapeutic grouping — antibiotics, analgesics, antihypertensives.',
            'columns' => [],
            'fields' => [],
            'importColumns' => 'code, name, description, display_order, active, facilities',
        ];
    }
}
