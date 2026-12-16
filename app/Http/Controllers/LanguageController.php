<?php

namespace App\Http\Controllers;

use App\Models\Language;

/** A4.10 — Language master; is_available marks languages offered in
 *  SMS templates and prints. Shared CRUD lives in MasterController. */
class LanguageController extends MasterController
{
    protected function modelClass(): string
    {
        return Language::class;
    }

    protected function component(): string
    {
        return 'Languages';
    }

    protected function routeBase(): string
    {
        return 'masters.languages';
    }

    protected function pageKey(): string
    {
        return 'A4.10';
    }

    protected function extraKeys(): array
    {
        return ['iso_code', 'is_available'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'iso_code' => ['required', 'string', 'alpha', 'min:2', 'max:8'],
            'is_available' => ['boolean'],
        ];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        return [
            'iso_code' => strtolower(trim((string) ($row['iso_code'] ?? ''))) ?: null,
            'is_available' => ! in_array(
                strtolower(trim((string) ($row['is_available'] ?? $row['available'] ?? '0'))),
                ['0', 'no', 'false', ''], true
            ),
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Language',
            'title' => 'Languages',
            'description' => 'Languages spoken by patients; available languages appear in SMS templates and prints.',
            'columns' => [
                ['key' => 'iso_code', 'header' => 'ISO'],
                ['key' => 'is_available', 'header' => 'For SMS / prints', 'type' => 'boolean'],
            ],
            'fields' => [
                ['name' => 'iso_code', 'label' => 'ISO language code', 'type' => 'text', 'required' => true,
                    'placeholder' => 'e.g. en, ar, din', 'span' => 'half'],
                ['name' => 'is_available', 'label' => 'Available for SMS and prints', 'type' => 'checkbox',
                    'hint' => 'Show in template language lists', 'span' => 'inline'],
            ],
            'importColumns' => 'code, name, iso_code, is_available, description, display_order, active, facilities',
        ];
    }
}
