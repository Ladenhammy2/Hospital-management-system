<?php

namespace App\Http\Controllers;

use App\Models\Clinic;
use App\Models\Department;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A2.2 — Clinic / sub-department master: the bookable unit under a
 *  department. Shared CRUD lives in MasterController. */
class ClinicController extends MasterController
{
    protected function modelClass(): string
    {
        return Clinic::class;
    }

    protected function component(): string
    {
        return 'Clinics';
    }

    protected function routeBase(): string
    {
        return 'masters.clinics';
    }

    protected function pageKey(): string
    {
        return 'A2.2';
    }

    protected function extraKeys(): array
    {
        return ['department_id', 'is_bookable', 'location', 'phone_extension'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $deptExists = Rule::exists('departments', 'id');
        if ($companyId) {
            $deptExists->where('company_id', $companyId);
        }

        return [
            'department_id' => ['required', 'integer', $deptExists],
            'is_bookable' => ['boolean'],
            'location' => ['nullable', 'string', 'max:255'],
            'phone_extension' => ['nullable', 'string', 'max:20'],
        ];
    }

    protected function props(): array
    {
        return [
            'departmentOptions' => Department::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
        ];
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name', 'department:id,name'];
    }

    protected function indexCounts(): array
    {
        return ['rooms'];
    }

    protected function rowLabels(Model $model): array
    {
        return [
            'department_name' => $model->department?->name,
            'rooms_count' => $model->rooms_count,
        ];
    }

    protected function auditExtras(Model $model): array
    {
        // Fresh query — the cached relation is stale right after the
        // FK changed in the same update() call.
        return ['department' => $model->department()->first()?->name];
    }

    protected function exportColumns(): array
    {
        return ['department'];
    }

    protected function exportExtras(Model $model): array
    {
        return ['department' => $model->department?->name];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        $deptId = null;
        $deptName = trim((string) ($row['department'] ?? ''));

        if ($deptName === '') {
            $errors[] = 'Department is required.';
        } else {
            $dept = Department::query()->where('name', $deptName)->first();
            if (! $dept) {
                $errors[] = "Unknown department “{$deptName}”.";
            } else {
                $deptId = $dept->id;
            }
        }

        return [
            'department_id' => $deptId,
            'is_bookable' => ! in_array(
                strtolower(trim((string) ($row['is_bookable'] ?? '1'))),
                ['0', 'no', 'false', ''], true
            ),
            'location' => trim((string) ($row['location'] ?? '')) ?: null,
            'phone_extension' => trim((string) ($row['phone_extension'] ?? '')) ?: null,
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Clinic',
            'title' => 'Sub-departments / Clinics',
            'description' => 'The bookable units under a department — appointments schedule into a clinic, and rooms hang under it. Uncheck "bookable" for purely organisational sub-departments.',
            'columns' => [
                ['key' => 'department_name', 'header' => 'Department'],
                ['key' => 'is_bookable', 'header' => 'Bookable', 'type' => 'boolean'],
                ['key' => 'rooms_count', 'header' => 'Rooms'],
                ['key' => 'location', 'header' => 'Location'],
            ],
            'fields' => [
                ['name' => 'department_id', 'label' => 'Department', 'type' => 'select', 'required' => true,
                    'optionsKey' => 'departmentOptions', 'span' => 'half',
                    'hint' => 'The department this clinic reports under'],
                ['name' => 'phone_extension', 'label' => 'Phone extension', 'type' => 'text',
                    'placeholder' => 'e.g. 214', 'span' => 'half'],
                ['name' => 'location', 'label' => 'Location', 'type' => 'text',
                    'placeholder' => 'e.g. Block B, 2nd floor', 'span' => 'half'],
                ['name' => 'is_bookable', 'label' => 'Bookable for appointments', 'type' => 'checkbox',
                    'hint' => 'Uncheck for a grouping sub-department that takes no bookings', 'span' => 'inline'],
            ],
            'importColumns' => 'code, name, department, is_bookable, location, phone_extension, description, display_order, active, facilities',
        ];
    }
}
