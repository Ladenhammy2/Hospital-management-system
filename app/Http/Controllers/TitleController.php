<?php

namespace App\Http\Controllers;

use App\Models\Gender;
use App\Models\Title;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A4.2 — Title (form of address) master. Shared CRUD lives in MasterController. */
class TitleController extends MasterController
{
    protected function modelClass(): string
    {
        return Title::class;
    }

    protected function component(): string
    {
        return 'Titles';
    }

    protected function routeBase(): string
    {
        return 'masters.titles';
    }

    protected function pageKey(): string
    {
        return 'A4.2';
    }

    protected function extraKeys(): array
    {
        return ['gender_id', 'is_professional'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $genderExists = Rule::exists('genders', 'id');
        if ($companyId) {
            $genderExists->where('company_id', $companyId);
        }

        return [
            'gender_id' => ['nullable', 'integer', $genderExists],
            'is_professional' => ['boolean'],
        ];
    }

    protected function props(): array
    {
        return [
            'genderOptions' => Gender::query()->where('active', true)
                ->orderBy('display_order')->orderBy('name')->get(['id', 'name']),
        ];
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name', 'gender:id,name'];
    }

    protected function rowLabels(Model $model): array
    {
        return ['gender' => $model->gender?->name];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        $genderId = null;
        $genderName = trim((string) ($row['gender'] ?? ''));

        if ($genderName !== '') {
            $gender = Gender::where('name', $genderName)->first();
            if (! $gender) {
                $errors[] = "Unknown gender “{$genderName}”.";
            } else {
                $genderId = $gender->id;
            }
        }

        return [
            'gender_id' => $genderId,
            'is_professional' => ! in_array(
                strtolower(trim((string) ($row['is_professional'] ?? $row['professional'] ?? '0'))),
                ['0', 'no', 'false', ''], true
            ),
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Title',
            'title' => 'Title',
            'description' => 'Forms of address: Mr, Mrs, Miss, Ms, Master, Dr, Prof, Rev.',
            'columns' => [
                ['key' => 'gender', 'header' => 'Gender'],
                ['key' => 'is_professional', 'header' => 'Professional', 'type' => 'boolean'],
            ],
            'fields' => [
                ['name' => 'gender_id', 'label' => 'Applicable gender', 'type' => 'select',
                    'optionsKey' => 'genderOptions', 'hint' => 'Helps suggest gender at registration', 'span' => 'half'],
                ['name' => 'is_professional', 'label' => 'Professional title', 'type' => 'checkbox',
                    'hint' => 'Dr, Prof, Rev…', 'span' => 'inline'],
            ],
            'importColumns' => 'code, name, description, display_order, active, gender, is_professional, facilities',
        ];
    }
}
