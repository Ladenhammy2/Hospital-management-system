<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\Store;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A2.8 — Store / stock-location master: main store, sub-stores and
 *  pharmacy stores that inventory hangs off. Shared CRUD in MasterController. */
class StoreController extends MasterController
{
    protected function modelClass(): string
    {
        return Store::class;
    }

    protected function component(): string
    {
        return 'Stores';
    }

    protected function routeBase(): string
    {
        return 'masters.stores';
    }

    protected function pageKey(): string
    {
        return 'A2.8';
    }

    protected function extraKeys(): array
    {
        return ['store_type', 'parent_id', 'department_id', 'location', 'phone_extension', 'allow_negative'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $parentExists = Rule::exists('stores', 'id');
        $deptExists = Rule::exists('departments', 'id');
        if ($companyId) {
            $parentExists->where('company_id', $companyId);
            $deptExists->where('company_id', $companyId);
        }

        return [
            'store_type' => ['required', Rule::in(Store::TYPES)],
            'parent_id' => array_filter(['nullable', 'integer', $parentExists,
                $ignoreId ? Rule::notIn([$ignoreId]) : null]),
            'department_id' => ['nullable', 'integer', $deptExists],
            'location' => ['nullable', 'string', 'max:255'],
            'phone_extension' => ['nullable', 'string', 'max:20'],
            'allow_negative' => ['boolean'],
        ];
    }

    protected function props(): array
    {
        return [
            'storeOptions' => Store::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'departmentOptions' => Department::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
        ];
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name', 'parent:id,name', 'department:id,name'];
    }

    protected function indexCounts(): array
    {
        return ['children'];
    }

    protected function rowLabels(Model $model): array
    {
        return [
            'parent_name' => $model->parent?->name,
            'department_name' => $model->department?->name,
        ];
    }

    protected function auditExtras(Model $model): array
    {
        return [
            'parent' => $model->parent()->first()?->name,
            'department' => $model->department()->first()?->name,
        ];
    }

    protected function exportColumns(): array
    {
        return ['parent', 'department'];
    }

    protected function exportExtras(Model $model): array
    {
        return [
            'parent' => $model->parent?->name,
            'department' => $model->department?->name,
        ];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        return [
            'store_type' => strtolower(trim((string) ($row['store_type'] ?? ''))) ?: null,
            'parent_id' => $this->named(Store::class, $row['parent'] ?? null, 'parent store', $errors),
            'department_id' => $this->named(Department::class, $row['department'] ?? null, 'department', $errors),
            'location' => trim((string) ($row['location'] ?? '')) ?: null,
            'phone_extension' => trim((string) ($row['phone_extension'] ?? '')) ?: null,
        ];
    }

    private function named(string $class, mixed $name, string $label, array &$errors): ?int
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
            'singular' => 'Store',
            'title' => 'Stores / Locations',
            'description' => 'Stock locations inventory hangs off — the main store, sub-stores, and pharmacy stores. A sub-store may link to its parent store and an owning department.',
            'columns' => [
                ['key' => 'store_type', 'header' => 'Type', 'type' => 'level'],
                ['key' => 'parent_name', 'header' => 'Parent store'],
                ['key' => 'department_name', 'header' => 'Department'],
                ['key' => 'location', 'header' => 'Location'],
            ],
            'fields' => [
                ['name' => 'store_type', 'label' => 'Store type', 'type' => 'select', 'required' => true,
                    'options' => [
                        ['id' => 'main', 'name' => 'Main store'],
                        ['id' => 'sub', 'name' => 'Sub-store'],
                        ['id' => 'pharmacy', 'name' => 'Pharmacy'],
                        ['id' => 'ward', 'name' => 'Ward stock'],
                        ['id' => 'procedure', 'name' => 'Procedure room'],
                    ],
                    'span' => 'half'],
                ['name' => 'parent_id', 'label' => 'Parent store', 'type' => 'select',
                    'optionsKey' => 'storeOptions', 'span' => 'half',
                    'hint' => 'Sub-stores report into a main store'],
                ['name' => 'department_id', 'label' => 'Owning department', 'type' => 'select',
                    'optionsKey' => 'departmentOptions', 'span' => 'half',
                    'hint' => 'e.g. the pharmacy store under Pharmacy'],
                ['name' => 'phone_extension', 'label' => 'Phone extension', 'type' => 'text',
                    'placeholder' => 'e.g. 214', 'span' => 'half'],
                ['name' => 'location', 'label' => 'Location', 'type' => 'text',
                    'placeholder' => 'e.g. Basement, Block A', 'span' => 'half'],
                ['name' => 'allow_negative', 'label' => 'Allow negative stock', 'type' => 'checkbox',
                    'hint' => 'I-3 — off by default; enables issuing past zero balance', 'span' => 'inline'],
            ],
            'importColumns' => 'code, name, store_type, parent, department, location, phone_extension, description, display_order, active, facilities',
        ];
    }
}
