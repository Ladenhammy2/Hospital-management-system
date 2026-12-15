<?php

namespace App\Http\Requests;

use App\Models\Role;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A1.2 — create a custom role. */
class RoleStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission('A1.2', 'create') ?? false;
    }

    public function rules(): array
    {
        return [
            'name' => [
                'required', 'string', 'max:50',
                Rule::unique('roles', 'name')->where('company_id', $this->user()?->company_id),
            ],
            'description' => ['nullable', 'string', 'max:255'],
            'data_scope' => ['required', Rule::in(Role::SCOPES)],
            'landing_page' => ['nullable', 'string', 'max:100', 'regex:/^\/[a-zA-Z0-9\/_-]*$/'],
            'requires_mfa' => ['boolean'],
            'active' => ['boolean'],
        ];
    }
}
