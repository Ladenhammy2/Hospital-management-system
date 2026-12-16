<?php

namespace App\Http\Requests;

use App\Models\Role;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A1.2 — update a role (predefined system roles included). */
class RoleUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission('A1.2', 'edit') ?? false;
    }

    public function rules(): array
    {
        // Route binding is explicit in the controller (S-5) — the param
        // is the raw id here, not a resolved model.
        $roleParam = $this->route('role');
        $roleId = is_object($roleParam) ? $roleParam->id : (int) $roleParam;

        return [
            'name' => [
                'required', 'string', 'max:50',
                Rule::unique('roles', 'name')->where('company_id', $this->user()?->company_id)->ignore($roleId),
            ],
            'description' => ['nullable', 'string', 'max:255'],
            'data_scope' => ['required', Rule::in(Role::SCOPES)],
            'landing_page' => ['nullable', 'string', 'max:100', 'regex:/^\/[a-zA-Z0-9\/_-]*$/'],
            'requires_mfa' => ['boolean'],
            'active' => ['boolean'],
        ];
    }
}
