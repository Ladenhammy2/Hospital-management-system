<?php

namespace App\Http\Controllers;

use App\Models\BedCategory;
use App\Models\Department;
use App\Models\Ward;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A2.3 — Ward / unit master: inpatient units holding beds (D-3
 *  reserve). Shared CRUD lives in MasterController. */
class WardController extends MasterController
{
    protected function modelClass(): string
    {
        return Ward::class;
    }

    protected function component(): string
    {
        return 'Wards';
    }

    protected function routeBase(): string
    {
        return 'masters.wards';
    }

    protected function pageKey(): string
    {
        return 'A2.3';
    }

    protected function extraKeys(): array
    {
        return ['department_id', 'bed_category_id', 'location', 'phone_extension'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $deptExists = Rule::exists('departments', 'id');
        $catExists = Rule::exists('bed_categories', 'id');
        if ($companyId) {
            $deptExists->where('company_id', $companyId);
            $catExists->where('company_id', $companyId);
        }

        return [
            'department_id' => ['nullable', 'integer', $deptExists],
            'bed_category_id' => ['nullable', 'integer', $catExists],
            'location' => ['nullable', 'string', 'max:255'],
            'phone_extension' => ['nullable', 'string', 'max:20'],
        ];
    }

    protected function props(): array
    {
        return [
            'departmentOptions' => Department::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'bedCategoryOptions' => BedCategory::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
        ];
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name', 'department:id,name', 'bedCategory:id,name'];
    }

    protected function indexCounts(): array
    {
        return ['beds'];
    }

    protected function rowLabels(Model $model): array
    {
        return [
            'department_name' => $model->department?->name,
            'bed_category_name' => $model->bedCategory?->name,
            'beds_count' => $model->beds_count,
        ];
    }

    protected function auditExtras(Model $model): array
    {
        // Fresh queries — cached relations go stale on same-request FK changes.
        return [
            'department' => $model->department()->first()?->name,
            'bed_category' => $model->bedCategory()->first()?->name,
        ];
    }

    protected function exportColumns(): array
    {
        return ['department', 'bed_category'];
    }

    protected function exportExtras(Model $model): array
    {
        return [
            'department' => $model->department?->name,
            'bed_category' => $model->bedCategory?->name,
        ];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        $deptId = $this->lookup(Department::class, $row['department'] ?? null, 'department', $errors);
        $catId = $this->lookup(BedCategory::class, $row['bed_category'] ?? null, 'bed category', $errors);

        return [
            'department_id' => $deptId,
            'bed_category_id' => $catId,
            'location' => trim((string) ($row['location'] ?? '')) ?: null,
            'phone_extension' => trim((string) ($row['phone_extension'] ?? '')) ?: null,
        ];
    }

    private function lookup(string $class, mixed $name, string $label, array &$errors): ?int
    {
        $name = trim((string) $name);
        if ($name === '') {
            return null;
        }

        $row = $class::query()->where('name', $name)->first();
        if (! $row) {
            $errors[] = "Unknown {$label} “{$name}”.";

            return null;
        }

        return $row->id;
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Ward',
            'title' => 'Units / Wards',
            'description' => 'Inpatient units that hold beds. The default bed category sets the tariff band for bed-day billing; the department link is optional.',
            'columns' => [
                ['key' => 'department_name', 'header' => 'Department'],
                ['key' => 'bed_category_name', 'header' => 'Tariff class'],
                ['key' => 'beds_count', 'header' => 'Beds'],
                ['key' => 'location', 'header' => 'Location'],
            ],
            'fields' => [
                ['name' => 'department_id', 'label' => 'Department', 'type' => 'select',
                    'optionsKey' => 'departmentOptions', 'span' => 'half',
                    'hint' => 'Optional owning department'],
                ['name' => 'bed_category_id', 'label' => 'Default tariff class', 'type' => 'select',
                    'optionsKey' => 'bedCategoryOptions', 'span' => 'half',
                    'hint' => 'Bed-day billing category — beds may override'],
                ['name' => 'phone_extension', 'label' => 'Phone extension', 'type' => 'text',
                    'placeholder' => 'e.g. 214', 'span' => 'half'],
                ['name' => 'location', 'label' => 'Location', 'type' => 'text',
                    'placeholder' => 'e.g. Block C, ground floor', 'span' => 'half'],
            ],
            'importColumns' => 'code, name, department, bed_category, location, phone_extension, description, display_order, active, facilities',
        ];
    }
}
