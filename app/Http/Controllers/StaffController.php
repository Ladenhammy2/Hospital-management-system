<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\Designation;
use App\Models\Gender;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** A3.1 — Staff/employee master: the register doctor profiles (A3.4)
 *  and schedules (A3.5) key off. Shared CRUD lives in
 *  MasterController. Served under /hr inside the HRM dropdown.
 *  Unlike lookup masters, staff names are NOT unique — the employee
 *  code is the identity. */
class StaffController extends MasterController
{
    protected function modelClass(): string
    {
        return Staff::class;
    }

    protected function component(): string
    {
        return 'Staff';
    }

    protected function routeBase(): string
    {
        return 'hr.staff';
    }

    protected function pageKey(): string
    {
        return 'A3.1';
    }

    protected function extraKeys(): array
    {
        return [
            'designation_id', 'department_id', 'gender_id', 'employment_type',
            'employment_status', 'date_joined', 'phone', 'email', 'id_number',
            'license_no', 'user_id',
        ];
    }

    /** Staff are people — names repeat; only the employee code is unique. */
    protected function commonRules(?int $companyId, ?int $ignoreId = null): array
    {
        $rules = parent::commonRules($companyId, $ignoreId);
        $rules['name'] = ['required', 'string', 'max:150'];

        return $rules;
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $scope = fn (string $table) => Rule::exists($table, 'id')
            ->when($companyId, fn ($r) => $r->where('company_id', $companyId));

        return [
            'designation_id' => ['required', 'integer', $scope('designations')],
            'department_id' => ['nullable', 'integer', $scope('departments')],
            'gender_id' => ['nullable', 'integer', $scope('genders')],
            'employment_type' => ['required', 'string', Rule::in(Staff::EMPLOYMENT_TYPES)],
            'employment_status' => ['required', 'string', Rule::in(Staff::EMPLOYMENT_STATUSES)],
            'date_joined' => ['nullable', 'date'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:150'],
            'id_number' => ['nullable', 'string', 'max:30',
                Rule::unique('staff', 'id_number')
                    ->when($companyId, fn ($r) => $r->where('company_id', $companyId))
                    ->ignore($ignoreId)],
            'license_no' => ['nullable', 'string', 'max:50'],
            'user_id' => ['nullable', 'integer', $scope('users'),
                Rule::unique('staff', 'user_id')->ignore($ignoreId)],
        ];
    }

    protected function props(): array
    {
        return [
            'designationOptions' => Designation::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'departmentOptions' => Department::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'genderOptions' => Gender::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'userOptions' => User::query()->where('status', 'active')->orderBy('name')
                ->get(['id', 'name', 'email'])
                ->map(fn (User $u) => ['id' => $u->id, 'name' => "{$u->name} ({$u->email})"])
                ->all(),
        ];
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name', 'designation:id,name,is_clinical', 'department:id,name', 'user:id,name,email'];
    }

    protected function rowLabels(Model $model): array
    {
        return [
            'designation_name' => $model->designation?->name,
            'department_name' => $model->department?->name,
            'type_label' => $model->employmentTypeLabel(),
            'status_label' => $model->employmentStatusLabel(),
            'is_clinical' => (bool) ($model->designation?->is_clinical),
            'user_email' => $model->user?->email,
        ];
    }

    protected function auditExtras(Model $model): array
    {
        return [
            'designation' => $model->designation()->first()?->name,
            'department' => $model->department()->first()?->name,
            'gender' => $model->gender()->first()?->name,
            'user' => $model->user()->first()?->email,
        ];
    }

    protected function exportColumns(): array
    {
        return ['designation', 'department', 'gender', 'user'];
    }

    protected function exportExtras(Model $model): array
    {
        return [
            'designation' => $model->designation?->name,
            'department' => $model->department?->name,
            'gender' => $model->gender?->name,
            'user' => $model->user?->email,
        ];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        $resolve = function (string $class, string $label) use ($row, &$errors) {
            $name = trim((string) ($row[strtolower($label)] ?? ''));
            if ($name === '') {
                return null;
            }
            $found = $class::query()->where('name', $name)->first();
            if (! $found) {
                $errors[] = "Unknown {$label} “{$name}”.";

                return null;
            }

            return $found->id;
        };

        $userId = null;
        $userEmail = trim((string) ($row['user'] ?? ''));
        if ($userEmail !== '') {
            $linked = User::query()->where('email', $userEmail)->first();
            if (! $linked) {
                $errors[] = "Unknown user “{$userEmail}”.";
            } else {
                $userId = $linked->id;
            }
        }

        return [
            'designation_id' => $resolve(Designation::class, 'Designation'),
            'department_id' => $resolve(Department::class, 'Department'),
            'gender_id' => $resolve(Gender::class, 'Gender'),
            'employment_type' => strtolower(trim((string) ($row['employment_type'] ?? ''))) ?: null,
            'employment_status' => strtolower(trim((string) ($row['employment_status'] ?? ''))) ?: 'active',
            'date_joined' => trim((string) ($row['date_joined'] ?? '')) ?: null,
            'phone' => trim((string) ($row['phone'] ?? '')) ?: null,
            'email' => trim((string) ($row['email'] ?? '')) ?: null,
            'id_number' => trim((string) ($row['id_number'] ?? '')) ?: null,
            'license_no' => trim((string) ($row['license_no'] ?? '')) ?: null,
            'user_id' => $userId,
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Staff member',
            'title' => 'Staff / Employees',
            'description' => 'The staff register — employment records, designations, department assignments and the user-account link. Clinical designations mark provider-eligible staff for doctor profiles and schedules.',
            'columns' => [
                ['key' => 'designation_name', 'header' => 'Designation'],
                ['key' => 'department_name', 'header' => 'Department'],
                ['key' => 'type_label', 'header' => 'Type', 'type' => 'level'],
                ['key' => 'status_label', 'header' => 'Employment', 'type' => 'level'],
                ['key' => 'is_clinical', 'header' => 'Provider', 'type' => 'boolean'],
                ['key' => 'user_email', 'header' => 'Linked user'],
            ],
            'fields' => [
                ['name' => 'designation_id', 'label' => 'Designation', 'type' => 'select', 'required' => true,
                    'optionsKey' => 'designationOptions', 'span' => 'half',
                    'hint' => 'Job title — clinical titles allow a doctor profile'],
                ['name' => 'department_id', 'label' => 'Department', 'type' => 'select',
                    'optionsKey' => 'departmentOptions', 'span' => 'half',
                    'hint' => 'Primary department the staff works in'],
                ['name' => 'gender_id', 'label' => 'Gender', 'type' => 'select',
                    'optionsKey' => 'genderOptions', 'span' => 'half'],
                ['name' => 'date_joined', 'label' => 'Date joined', 'type' => 'date', 'span' => 'half'],
                ['name' => 'employment_type', 'label' => 'Employment type', 'type' => 'select', 'required' => true,
                    'options' => [
                        ['id' => 'permanent', 'name' => 'Permanent'],
                        ['id' => 'contract', 'name' => 'Contract'],
                        ['id' => 'locum', 'name' => 'Locum'],
                        ['id' => 'intern', 'name' => 'Intern'],
                        ['id' => 'volunteer', 'name' => 'Volunteer'],
                    ],
                    'span' => 'half'],
                ['name' => 'employment_status', 'label' => 'Employment status', 'type' => 'select', 'required' => true,
                    'options' => [
                        ['id' => 'active', 'name' => 'Active'],
                        ['id' => 'on_leave', 'name' => 'On leave'],
                        ['id' => 'suspended', 'name' => 'Suspended'],
                        ['id' => 'exited', 'name' => 'Exited'],
                    ],
                    'span' => 'half'],
                ['name' => 'phone', 'label' => 'Phone', 'type' => 'text', 'span' => 'half',
                    'placeholder' => '+2547…'],
                ['name' => 'email', 'label' => 'Email', 'type' => 'text', 'span' => 'half',
                    'placeholder' => 'staff@clinic.test'],
                ['name' => 'id_number', 'label' => 'National ID / passport', 'type' => 'text', 'span' => 'half',
                    'hint' => 'Unique per company'],
                ['name' => 'license_no', 'label' => 'Licence / registration no.', 'type' => 'text', 'span' => 'half',
                    'hint' => 'Professional licence (KMPDC, NCK…)'],
                ['name' => 'user_id', 'label' => 'Linked user account', 'type' => 'select',
                    'optionsKey' => 'userOptions', 'span' => 'full',
                    'hint' => 'Optional — ties this record to a login account (one user per staff record)'],
            ],
            'importColumns' => 'code, name, designation, department, gender, employment_type, employment_status, date_joined, phone, email, id_number, license_no, user, description, display_order, active, facilities',
        ];
    }
}
