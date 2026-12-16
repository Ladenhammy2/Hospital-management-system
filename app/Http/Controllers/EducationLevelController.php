<?php

namespace App\Http\Controllers;

use App\Models\EducationLevel;

/** A4.7 — Education level master; rank orders levels lowest→highest.
 *  Shared CRUD lives in MasterController. */
class EducationLevelController extends MasterController
{
    protected function modelClass(): string
    {
        return EducationLevel::class;
    }

    protected function component(): string
    {
        return 'EducationLevels';
    }

    protected function routeBase(): string
    {
        return 'masters.education-levels';
    }

    protected function pageKey(): string
    {
        return 'A4.7';
    }

    protected function extraKeys(): array
    {
        return ['rank'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return ['rank' => ['required', 'integer', 'min:0', 'max:65535']];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        $rank = trim((string) ($row['rank'] ?? ''));

        return ['rank' => $rank === '' ? null : (int) $rank];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Education level',
            'title' => 'Education Level',
            'description' => 'Highest education completed, ranked lowest to highest for analysis.',
            'columns' => [
                ['key' => 'rank', 'header' => 'Rank'],
            ],
            'fields' => [
                ['name' => 'rank', 'label' => 'Rank', 'type' => 'number', 'required' => true,
                    'hint' => 'Orders levels lowest → highest for analysis', 'span' => 'half'],
            ],
            'importColumns' => 'code, name, rank, description, display_order, active, facilities',
        ];
    }
}
