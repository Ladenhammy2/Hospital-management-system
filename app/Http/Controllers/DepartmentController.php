<?php

namespace App\Http\Controllers;

use App\Models\CostCenter;
use App\Models\Department;
use App\Models\Staff;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A2.1 — Department master: organisation structure. Type (clinical/
 * diagnostic/support/administrative), OPD/IPD flags (D-3), optional
 * parent grouping, facility pivot. Shared CRUD lives in MasterController. */
class DepartmentController extends MasterController
{
    protected function modelClass(): string
    {
        return Department::class;
    }

    protected function component(): string
    {
        return 'Departments';
    }

    protected function routeBase(): string
    {
        return 'masters.departments';
    }

    protected function pageKey(): string
    {
        return 'A2.1';
    }

    protected function extraKeys(): array
    {
        return [
            'department_type', 'serves_opd', 'serves_ipd',
            'parent_id', 'cost_center_id', 'head_staff_id', 'phone_extension', 'location',
        ];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $parentExists = Rule::exists('departments', 'id');
        $ccExists = Rule::exists('cost_centers', 'id');
        $headExists = Rule::exists('staff', 'id');
        if ($companyId) {
            $parentExists->where('company_id', $companyId);
            $ccExists->where('company_id', $companyId);
            $headExists->where('company_id', $companyId);
        }

        return [
            'department_type' => ['required', Rule::in(Department::TYPES)],
            'serves_opd' => ['boolean'],
            'serves_ipd' => ['boolean'],
            // A dept can't parent itself (deeper cycles are harmless —
            // parent is display grouping only).
            'parent_id' => array_filter(['nullable', 'integer', $parentExists,
                $ignoreId ? Rule::notIn([$ignoreId]) : null]),
            'cost_center_id' => ['nullable', 'integer', $ccExists],
            'head_staff_id' => ['nullable', 'integer', $headExists],
            'phone_extension' => ['nullable', 'string', 'max:20'],
            'location' => ['nullable', 'string', 'max:255'],
        ];
    }

    protected function props(): array
    {
        return [
            'departmentOptions' => Department::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'costCenterOptions' => CostCenter::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'staffOptions' => Staff::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
        ];
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name', 'parent:id,name', 'costCenter:id,name', 'headStaff:id,name'];
    }

    protected function indexCounts(): array
    {
        // users is branch-scoped on the related model — lift scopes so
        // the column shows true company-wide staff, matching usageCount.
        return [
            'children',
            'users as staff_all' => fn ($q) => $q->withoutGlobalScopes(),
        ];
    }

    protected function rowLabels(Model $model): array
    {
        return [
            'parent_name' => $model->parent?->name,
            'cost_center_name' => $model->costCenter?->name,
            'head_name' => $model->headStaff?->name,
            'staff_count' => $model->staff_all,
        ];
    }

    protected function auditExtras(Model $model): array
    {
        // Fresh queries — cached relations go stale on same-request FK changes.
        return [
            'parent' => $model->parent()->first()?->name,
            'cost_center' => $model->costCenter()->first()?->name,
            'head' => $model->headStaff()->first()?->name,
        ];
    }

    protected function exportColumns(): array
    {
        return ['parent', 'cost_center', 'head'];
    }

    protected function exportExtras(Model $model): array
    {
        return [
            'parent' => $model->parent?->name,
            'cost_center' => $model->costCenter?->name,
            'head' => $model->headStaff?->name,
        ];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        $parentId = null;
        $parentName = trim((string) ($row['parent'] ?? ''));

        if ($parentName !== '') {
            $parent = Department::query()->where('name', $parentName)->first();
            if (! $parent) {
                $errors[] = "Unknown parent department “{$parentName}”.";
            } else {
                $parentId = $parent->id;
            }
        }

        $ccId = null;
        $ccName = trim((string) ($row['cost_center'] ?? ''));

        if ($ccName !== '') {
            $cc = CostCenter::query()->where('name', $ccName)->first();
            if (! $cc) {
                $errors[] = "Unknown cost center “{$ccName}”.";
            } else {
                $ccId = $cc->id;
            }
        }

        $headId = null;
        $headName = trim((string) ($row['head'] ?? ''));

        if ($headName !== '') {
            $head = Staff::query()->where('name', $headName)->first();
            if (! $head) {
                $errors[] = "Unknown staff member “{$headName}”.";
            } else {
                $headId = $head->id;
            }
        }

        return [
            'department_type' => strtolower(trim((string) ($row['department_type'] ?? ''))) ?: null,
            'serves_opd' => ! in_array(
                strtolower(trim((string) ($row['serves_opd'] ?? '1'))),
                ['0', 'no', 'false', ''], true
            ),
            'serves_ipd' => ! in_array(
                strtolower(trim((string) ($row['serves_ipd'] ?? '0'))),
                ['0', 'no', 'false', ''], true
            ),
            'parent_id' => $parentId,
            'cost_center_id' => $ccId,
            'head_staff_id' => $headId,
            'phone_extension' => trim((string) ($row['phone_extension'] ?? '')) ?: null,
            'location' => trim((string) ($row['location'] ?? '')) ?: null,
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Department',
            'title' => 'Departments',
            'description' => 'Organisation structure: clinical, diagnostic, support and administrative departments. OPD/IPD flags reserve inpatient use; the facility pivot limits where a department operates.',
            'columns' => [
                ['key' => 'department_type', 'header' => 'Type', 'type' => 'level'],
                ['key' => 'parent_name', 'header' => 'Parent'],
                ['key' => 'serves_opd', 'header' => 'OPD', 'type' => 'boolean'],
                ['key' => 'serves_ipd', 'header' => 'IPD', 'type' => 'boolean'],
                ['key' => 'staff_count', 'header' => 'Staff'],
                ['key' => 'cost_center_name', 'header' => 'Cost center'],
                ['key' => 'head_name', 'header' => 'Head'],
                ['key' => 'location', 'header' => 'Location'],
            ],
            'fields' => [
                ['name' => 'department_type', 'label' => 'Department type', 'type' => 'select', 'required' => true,
                    'options' => [
                        ['id' => 'clinical', 'name' => 'Clinical'],
                        ['id' => 'diagnostic', 'name' => 'Diagnostic'],
                        ['id' => 'support', 'name' => 'Support'],
                        ['id' => 'administrative', 'name' => 'Administrative'],
                    ],
                    'span' => 'half'],
                ['name' => 'parent_id', 'label' => 'Parent department', 'type' => 'select',
                    'optionsKey' => 'departmentOptions', 'span' => 'half',
                    'hint' => 'Optional grouping (e.g. Medicine → Gastroenterology)'],
                ['name' => 'cost_center_id', 'label' => 'Cost center', 'type' => 'select',
                    'optionsKey' => 'costCenterOptions', 'span' => 'half',
                    'hint' => 'GL rollup this department posts to'],
                ['name' => 'head_staff_id', 'label' => 'Department head', 'type' => 'select',
                    'optionsKey' => 'staffOptions', 'span' => 'half',
                    'hint' => 'The staff member leading this department'],
                ['name' => 'phone_extension', 'label' => 'Phone extension', 'type' => 'text',
                    'placeholder' => 'e.g. 214', 'span' => 'half'],
                ['name' => 'location', 'label' => 'Location', 'type' => 'text',
                    'placeholder' => 'e.g. Block B, 2nd floor', 'span' => 'half'],
                ['name' => 'serves_opd', 'label' => 'Serves outpatients (OPD)', 'type' => 'checkbox',
                    'hint' => 'Appointments and visits can book into this department', 'span' => 'inline'],
                ['name' => 'serves_ipd', 'label' => 'Serves inpatients (IPD)', 'type' => 'checkbox',
                    'hint' => 'Reserved for admissions once IPD workflows land', 'span' => 'inline'],
            ],
            'importColumns' => 'code, name, department_type, parent, cost_center, head, serves_opd, serves_ipd, phone_extension, location, description, display_order, active, facilities',
        ];
    }
}
