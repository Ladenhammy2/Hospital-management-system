<?php

namespace App\Http\Controllers;

use App\Models\QualificationType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A3.9 — Qualification types: credential categories staff records
 *  tag (MBBS, RN, BPharm, diplomas, certificates). Shared CRUD lives
 *  in MasterController. Served under /hr inside the HRM dropdown. */
class QualificationTypeController extends MasterController
{
    protected function modelClass(): string
    {
        return QualificationType::class;
    }

    protected function component(): string
    {
        return 'QualificationTypes';
    }

    protected function routeBase(): string
    {
        return 'hr.qualification-types';
    }

    protected function pageKey(): string
    {
        return 'A3.9';
    }

    protected function extraKeys(): array
    {
        return ['level'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'level' => ['nullable', 'string', Rule::in(QualificationType::LEVELS)],
        ];
    }

    protected function rowLabels(Model $model): array
    {
        return ['level_label' => $model->levelLabel()];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        $level = strtolower(trim((string) ($row['level'] ?? ''))) ?: null;

        if ($level && ! in_array($level, QualificationType::LEVELS, true)) {
            $errors[] = "Unknown level “{$level}” (certificate|diploma|degree|masters|doctorate).";
            $level = null;
        }

        return ['level' => $level];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Qualification type',
            'title' => 'Qualification Types',
            'description' => 'Credential categories — degrees, diplomas, certificates — that staff records tag (MBBS, RN, BPharm…).',
            'columns' => [
                ['key' => 'level_label', 'header' => 'Level', 'type' => 'level'],
            ],
            'fields' => [
                ['name' => 'level', 'label' => 'Education level', 'type' => 'select',
                    'options' => [
                        ['id' => 'certificate', 'name' => 'Certificate'],
                        ['id' => 'diploma', 'name' => 'Diploma'],
                        ['id' => 'degree', 'name' => 'Degree'],
                        ['id' => 'masters', 'name' => 'Masters'],
                        ['id' => 'doctorate', 'name' => 'Doctorate'],
                    ],
                    'span' => 'half', 'hint' => 'The education tier this credential sits at'],
            ],
            'importColumns' => 'code, name, level, description, display_order, active, facilities',
        ];
    }
}
