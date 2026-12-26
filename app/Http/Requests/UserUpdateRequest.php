<?php

namespace App\Http\Requests;

use App\Models\Role;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * A1.1 — admin edits a login account. Password is optional here;
 * when provided it is treated as a reset (forces change on next login).
 */
class UserUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission('A1.1', 'edit') ?? false;
    }

    public function rules(): array
    {
        // Route binding is explicit in the controller (S-5) — the param
        // is the raw id here, not a resolved model.
        $userParam = $this->route('user');
        $userId = is_object($userParam) ? $userParam->id : (int) $userParam;
        $company = $this->user()?->company_id;

        // Scope lookups to the actor's tenant — a null company means a
        // tenant-less superuser context where scoping can't apply.
        $roleExists = Rule::exists('roles', 'id');
        $branchExists = Rule::exists('branches', 'id');
        $deptExists = Rule::exists('departments', 'id');
        $storeExists = Rule::exists('stores', 'id');
        $modalityExists = Rule::exists('imaging_modalities', 'id');
        $sectionExists = Rule::exists('lab_sections', 'id');
        if ($company) {
            $roleExists->where('company_id', $company);
            $branchExists->where('company_id', $company);
            $deptExists->where('company_id', $company);
            $storeExists->where('company_id', $company);
            $modalityExists->where('company_id', $company);
            $sectionExists->where('company_id', $company);
        }

        return [
            'name' => ['required', 'string', 'max:100'],
            'username' => ['required', 'string', 'min:4', 'max:30', Rule::unique('users', 'username')->ignore($userId)],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:150', Rule::unique('users', 'email')->ignore($userId)],
            'phone' => ['nullable', 'string', 'max:30'],
            'password' => ['nullable', 'confirmed', Password::defaults()],
            'primary_role_id' => ['required', $roleExists],
            'role_ids' => ['array'],
            'role_ids.*' => [$roleExists],
            'branch_id' => ['required', $branchExists],
            'facility_ids' => ['array'],
            'facility_ids.*' => [$branchExists],
            'department_ids' => ['array'],
            'department_ids.*' => [$deptExists],
            'store_ids' => ['array'],
            'store_ids.*' => [$storeExists],
            'imaging_modality_ids' => ['array'],
            'imaging_modality_ids.*' => [$modalityExists],
            'lab_section_ids' => ['array'],
            'lab_section_ids.*' => [$sectionExists],
            'status' => ['required', Rule::in(['active', 'suspended'])],
            'valid_from' => ['nullable', 'date'],
            'valid_to' => ['nullable', 'date', 'after_or_equal:valid_from'],
        ];
    }

    /**
     * Separation of duties: only an Administrator may grant or keep an
     * account on the Administrator role.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $adminRoleIds = Role::withoutCompanyScope(fn ($q) => $q->where('is_system', true)->where('name', 'Administrator')->pluck('id'));
            $requested = collect([$this->primary_role_id, ...(array) $this->role_ids])->filter()->map('intval');

            if ($requested->intersect($adminRoleIds)->isNotEmpty() && ! $this->user()->isAdministrator()) {
                $validator->errors()->add('primary_role_id', 'Only an Administrator can assign the Administrator role.');
            }
        });
    }
}
