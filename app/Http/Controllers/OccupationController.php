<?php

namespace App\Http\Controllers;

use App\Models\Occupation;

/** A4.6 — Occupation master; occupation_group buckets rows for
 *  occupational-health statistics. Shared CRUD lives in MasterController. */
class OccupationController extends MasterController
{
    protected function modelClass(): string
    {
        return Occupation::class;
    }

    protected function component(): string
    {
        return 'Occupations';
    }

    protected function routeBase(): string
    {
        return 'masters.occupations';
    }

    protected function pageKey(): string
    {
        return 'A4.6';
    }

    protected function extraKeys(): array
    {
        return ['occupation_group'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return ['occupation_group' => ['nullable', 'string', 'max:100']];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        return ['occupation_group' => trim((string) ($row['occupation_group'] ?? '')) ?: null];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Occupation',
            'title' => 'Occupation',
            'description' => 'Patient occupations for demographics and occupational-health statistics.',
            'columns' => [
                ['key' => 'occupation_group', 'header' => 'Group'],
            ],
            'fields' => [
                ['name' => 'occupation_group', 'label' => 'Occupation group', 'type' => 'text',
                    'placeholder' => 'e.g. Health worker, Farmer, Student', 'span' => 'half'],
            ],
            'importColumns' => 'code, name, description, display_order, active, occupation_group, facilities',
        ];
    }
}
