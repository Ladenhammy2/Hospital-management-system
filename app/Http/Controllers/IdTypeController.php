<?php

namespace App\Http\Controllers;

use App\Models\IdType;

/** A4.13 — ID type master: identity documents accepted at
 *  registration. Shared CRUD lives in MasterController. */
class IdTypeController extends MasterController
{
    protected function modelClass(): string
    {
        return IdType::class;
    }

    protected function component(): string
    {
        return 'IdTypes';
    }

    protected function routeBase(): string
    {
        return 'masters.id-types';
    }

    protected function pageKey(): string
    {
        return 'A4.13';
    }

    protected function extraKeys(): array
    {
        return ['format_pattern', 'example', 'has_expiry', 'must_be_unique', 'accepted_for_insurance'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'format_pattern' => ['nullable', 'string', 'max:255'],
            'example' => ['nullable', 'string', 'max:100'],
            'has_expiry' => ['boolean'],
            'must_be_unique' => ['boolean'],
            'accepted_for_insurance' => ['boolean'],
        ];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        $bool = fn (string $key) => ! in_array(
            strtolower(trim((string) ($row[$key] ?? '0'))), ['0', 'no', 'false', ''], true
        );

        return [
            'format_pattern' => trim((string) ($row['format_pattern'] ?? '')) ?: null,
            'example' => trim((string) ($row['example'] ?? '')) ?: null,
            'has_expiry' => $bool('has_expiry'),
            'must_be_unique' => $bool('must_be_unique'),
            'accepted_for_insurance' => $bool('accepted_for_insurance'),
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'ID type',
            'title' => 'ID Types',
            'description' => 'Identity documents accepted at registration: National ID, Passport, Refugee ID, Driver\'s licence, Birth certificate, Staff ID.',
            'columns' => [
                ['key' => 'has_expiry', 'header' => 'Has expiry', 'type' => 'boolean'],
                ['key' => 'must_be_unique', 'header' => 'Unique per patient', 'type' => 'boolean'],
                ['key' => 'accepted_for_insurance', 'header' => 'Insurance', 'type' => 'boolean'],
            ],
            'fields' => [
                ['name' => 'format_pattern', 'label' => 'Format pattern', 'type' => 'text',
                    'placeholder' => 'Regex for the ID number', 'span' => 'half'],
                ['name' => 'example', 'label' => 'Example', 'type' => 'text',
                    'placeholder' => 'Hint shown at entry', 'span' => 'half'],
                ['name' => 'has_expiry', 'label' => 'Has expiry date', 'type' => 'checkbox',
                    'hint' => 'Registration asks for expiry', 'span' => 'inline'],
                ['name' => 'must_be_unique', 'label' => 'Must be unique', 'type' => 'checkbox',
                    'hint' => 'Blocks the same ID on two patients', 'span' => 'inline'],
                ['name' => 'accepted_for_insurance', 'label' => 'Accepted for insurance', 'type' => 'checkbox',
                    'hint' => 'Usable as the insurance member ID', 'span' => 'inline'],
            ],
            'importColumns' => 'code, name, format_pattern, example, has_expiry, must_be_unique, accepted_for_insurance, description, display_order, active, facilities',
        ];
    }
}
