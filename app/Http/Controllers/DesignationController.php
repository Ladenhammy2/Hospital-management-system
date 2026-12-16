<?php

namespace App\Http\Controllers;

use App\Models\Designation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A3.2 — Designation master: job titles classifying staff; the
 *  clinical flag gates who may carry a doctor profile.
 *  Shared CRUD lives in MasterController. Served under /hr so it
 *  sits inside the HRM dropdown. */
class DesignationController extends MasterController
{
    protected function modelClass(): string
    {
        return Designation::class;
    }

    protected function component(): string
    {
        return 'Designations';
    }

    protected function routeBase(): string
    {
        return 'hr.designations';
    }

    protected function pageKey(): string
    {
        return 'A3.2';
    }

    protected function extraKeys(): array
    {
        return ['category', 'seniority', 'is_clinical'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'category' => ['required', 'string', Rule::in(Designation::CATEGORIES)],
            'seniority' => ['nullable', 'string', Rule::in(Designation::SENIORITIES)],
            'is_clinical' => ['boolean'],
        ];
    }

    protected function rowLabels(Model $model): array
    {
        return [
            'category_name' => $model->categoryLabel(),
            'seniority_name' => $model->seniority ? ucfirst($model->seniority) : null,
        ];
    }

    protected function auditExtras(Model $model): array
    {
        return ['category_label' => $model->categoryLabel()];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        return [
            'category' => strtolower(trim((string) ($row['category'] ?? ''))) ?: null,
            'seniority' => strtolower(trim((string) ($row['seniority'] ?? ''))) ?: null,
            'is_clinical' => in_array(strtolower(trim((string) ($row['is_clinical'] ?? '0'))), ['1', 'yes', 'true'], true),
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Designation',
            'title' => 'Designations',
            'description' => 'Job titles that classify staff. The clinical flag marks designations whose holders may carry a doctor profile and be scheduled as providers.',
            'columns' => [
                ['key' => 'category_name', 'header' => 'Category'],
                ['key' => 'seniority_name', 'header' => 'Seniority', 'type' => 'level'],
                ['key' => 'is_clinical', 'header' => 'Clinical', 'type' => 'boolean'],
            ],
            'fields' => [
                ['name' => 'category', 'label' => 'Category', 'type' => 'select', 'required' => true,
                    'options' => [
                        ['id' => 'medical', 'name' => 'Medical'],
                        ['id' => 'nursing', 'name' => 'Nursing'],
                        ['id' => 'allied_health', 'name' => 'Allied health'],
                        ['id' => 'administrative', 'name' => 'Administrative'],
                        ['id' => 'support', 'name' => 'Support services'],
                    ],
                    'span' => 'half',
                    'hint' => 'Job family this title belongs to'],
                ['name' => 'seniority', 'label' => 'Seniority level', 'type' => 'select',
                    'options' => [
                        ['id' => 'entry', 'name' => 'Entry'],
                        ['id' => 'junior', 'name' => 'Junior'],
                        ['id' => 'mid', 'name' => 'Mid'],
                        ['id' => 'senior', 'name' => 'Senior'],
                        ['id' => 'lead', 'name' => 'Lead'],
                        ['id' => 'consultant', 'name' => 'Consultant'],
                    ],
                    'span' => 'half',
                    'hint' => 'Optional grade band for the title'],
                ['name' => 'is_clinical', 'label' => 'Clinical role', 'type' => 'checkbox',
                    'span' => 'half',
                    'hint' => 'Holders may carry a doctor profile and be booked as providers'],
            ],
            'importColumns' => 'code, name, category, seniority, is_clinical, description, display_order, active, facilities',
        ];
    }
}
