<?php

namespace App\Http\Controllers;

use App\Models\Gender;

/** A4.1 — Gender master. Shared CRUD lives in MasterController. */
class GenderController extends MasterController
{
    protected function modelClass(): string
    {
        return Gender::class;
    }

    protected function component(): string
    {
        return 'Genders';
    }

    protected function routeBase(): string
    {
        return 'masters.genders';
    }

    protected function pageKey(): string
    {
        return 'A4.1';
    }

    protected function extraKeys(): array
    {
        return ['standard_code'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return ['standard_code' => ['required', 'string', 'max:10']];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        return ['standard_code' => trim((string) ($row['standard_code'] ?? ''))];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Gender',
            'title' => 'Gender',
            'description' => 'Gender values used on patient records and reports.',
            'columns' => [
                ['key' => 'standard_code', 'header' => 'Std code'],
            ],
            'fields' => [
                ['name' => 'standard_code', 'label' => 'Standard code', 'type' => 'text',
                    'required' => true, 'hint' => 'M, F, O or U — feeds HL7 and national reports', 'placeholder' => 'e.g. M', 'span' => 'half'],
            ],
            'importColumns' => 'code, standard_code, name, description, display_order, active, facilities',
        ];
    }
}
