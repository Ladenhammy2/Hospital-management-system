<?php

namespace App\Http\Controllers;

use App\Http\Requests\RoleStoreRequest;
use App\Http\Requests\RoleUpdateRequest;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A1.2 — Roles. The seeded matrix roles are system-predefined
 * (is_system): they can be edited but never deleted. Custom roles
 * may be deleted only while no user is assigned.
 */
class RoleController extends Controller
{
    /** Explicit scoped resolution — implicit binding runs before the
     *  tenant context middleware, so a foreign-company role id could
     *  otherwise bind unscoped. 404, never 403 (S-5). */
    protected function findRole(mixed $id): Role
    {
        return Role::query()->findOrFail($id);
    }

    public function index(): Response
    {
        $roles = Role::query()
            ->orderByDesc('is_system')
            ->orderBy('name')
            ->get()
            ->map(fn (Role $r) => [
                'id' => $r->id,
                'name' => $r->name,
                'description' => $r->description,
                'data_scope' => $r->data_scope,
                'requires_mfa' => $r->requires_mfa,
                'is_system' => $r->is_system,
                'active' => $r->active,
                'users_count' => $this->usersCount($r),
                'permissions_count' => $r->permissions()->where('can_view', true)->count(),
            ]);

        return Inertia::render('Roles/Index', ['roles' => $roles]);
    }

    public function create(): Response
    {
        return Inertia::render('Roles/Form', ['role' => null, 'scopes' => Role::SCOPES]);
    }

    public function store(RoleStoreRequest $request): RedirectResponse
    {
        $data = $request->validated();

        $role = new Role;
        $role->forceFill([
            'company_id' => $request->user()->company_id,
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'data_scope' => $data['data_scope'],
            'landing_page' => $data['landing_page'] ?? '/dashboard',
            'requires_mfa' => $data['requires_mfa'] ?? false,
            'active' => $data['active'] ?? true,
            'is_system' => false,
        ])->save();

        AuditLogger::record('create', $role, new: $role->only([
            'name', 'data_scope', 'requires_mfa', 'active',
        ]), module: 'security', pageKey: 'A1.2');

        return redirect()->route('roles.index')->with('success', "Role {$role->name} created.");
    }

    public function edit($id): Response
    {
        $role = $this->findRole($id);

        return Inertia::render('Roles/Form', [
            'role' => $role->only([
                'id', 'name', 'description', 'data_scope', 'landing_page',
                'requires_mfa', 'active', 'is_system',
            ]),
            'scopes' => Role::SCOPES,
        ]);
    }

    public function update(RoleUpdateRequest $request, $id): RedirectResponse
    {
        $role = $this->findRole($id);
        $this->guardSystemRole($role);

        $data = $request->validated();
        $old = $role->only(['name', 'description', 'data_scope', 'landing_page', 'requires_mfa', 'active']);

        $role->forceFill([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'data_scope' => $data['data_scope'],
            'landing_page' => $data['landing_page'] ?? '/dashboard',
            'requires_mfa' => $data['requires_mfa'] ?? false,
            'active' => $data['active'] ?? true,
        ])->save();

        AuditLogger::record('update', $role, old: $old, new: $role->only(array_keys($old)), module: 'security', pageKey: 'A1.2');

        return redirect()->route('roles.index')->with('success', "Role {$role->name} updated.");
    }

    /**
     * System-predefined roles (matrix, MFA flags, scope) may only be
     * changed by an Administrator — prevents privilege tampering and
     * admin lockout by lower-privileged editors.
     */
    protected function guardSystemRole(Role $role): void
    {
        if ($role->is_system && ! request()->user()->isAdministrator()) {
            AuditLogger::record('denied', $role, module: 'security', pageKey: 'A1.2', reason: 'Attempted to modify a system-predefined role');
            abort(403);
        }
    }

    public function destroy($id): RedirectResponse
    {
        $role = $this->findRole($id);
        $this->guardSystemRole($role);

        if ($role->is_system) {
            return back()->withErrors(['delete' => 'System-predefined roles cannot be deleted.']);
        }

        if ($this->usersCount($role) > 0) {
            return back()->withErrors(['delete' => 'This role still has assigned users.']);
        }

        $role->permissions()->delete();
        $role->delete();

        AuditLogger::record('delete', $role, old: $role->only(['name', 'data_scope']), module: 'security', pageKey: 'A1.2');

        return redirect()->route('roles.index')->with('success', "Role {$role->name} deleted.");
    }

    /**
     * A1.3 — permission matrix editor. Pages come exclusively from the
     * permissions registry (existing system pages only).
     */
    public function permissions($id): Response
    {
        $role = $this->findRole($id);
        $this->guardSystemRole($role);

        $granted = $role->permissions()->get()->keyBy('page_key');

        return Inertia::render('Roles/Permissions', [
            'role' => $role->only(['id', 'name', 'data_scope', 'is_system', 'requires_mfa']),
            'sections' => collect(config('permissions.sections'))->map(fn ($pages, $key) => [
                'key' => $key,
                'label' => $pages['label'],
                'pages' => collect($pages['pages'])->map(fn ($label, $pageKey) => [
                    'key' => $pageKey,
                    'label' => $label,
                ])->values(),
            ])->values(),
            'matrix' => $granted->map(fn (RolePermission $p) => [
                'view' => $p->can_view,
                'create' => $p->can_create,
                'edit' => $p->can_edit,
                'void' => $p->can_void,
                'approve' => $p->can_approve,
                'export' => $p->can_export,
                'limit' => $p->limit_value !== null ? (float) $p->limit_value : null,
            ]),
            'capabilities' => RolePermission::CAPABILITIES,
        ]);
    }

    /**
     * Sync the matrix: registry page keys are the only ones accepted —
     * any key not in the registry is ignored, and rows where every
     * capability is false are removed to keep the table clean.
     */
    public function updatePermissions(Request $request, $id): RedirectResponse
    {
        $role = $this->findRole($id);
        $this->guardSystemRole($role);

        $data = $request->validate([
            'permissions' => ['array'],
            'permissions.*.view' => ['boolean'],
            'permissions.*.create' => ['boolean'],
            'permissions.*.edit' => ['boolean'],
            'permissions.*.void' => ['boolean'],
            'permissions.*.approve' => ['boolean'],
            'permissions.*.export' => ['boolean'],
            'permissions.*.limit' => ['nullable', 'numeric', 'min:0'],
        ]);

        $registryKeys = collect(config('permissions.sections'))
            ->flatMap(fn (array $section) => array_keys($section['pages']))
            ->all();

        $submitted = $data['permissions'] ?? [];
        $actor = $request->user();

        // Anti-escalation: you can only grant capabilities you hold yourself.
        foreach ($registryKeys as $key) {
            foreach (RolePermission::CAPABILITIES as $cap) {
                if (! empty($submitted[$key][$cap]) && ! $actor->hasPermission($key, $cap)) {
                    AuditLogger::record('denied', $role, module: 'security', pageKey: 'A1.3', reason: "Tried to grant un-held capability {$key}.{$cap}");

                    return back()->withErrors(['permissions' => "You cannot grant \"{$key}.{$cap}\" — it exceeds your own permissions."]);
                }
            }
        }

        $changed = 0;

        foreach ($registryKeys as $pageKey) {
            $caps = $submitted[$pageKey] ?? [];

            $limit = $caps['limit'] ?? null;
            $row = [
                'can_view' => (bool) ($caps['view'] ?? false),
                'can_create' => (bool) ($caps['create'] ?? false),
                'can_edit' => (bool) ($caps['edit'] ?? false),
                'can_void' => (bool) ($caps['void'] ?? false),
                'can_approve' => (bool) ($caps['approve'] ?? false),
                'can_export' => (bool) ($caps['export'] ?? false),
                'limit_value' => ($limit === null || $limit === '') ? null : $limit,
            ];

            if (! in_array(true, array_slice($row, 0, 6), true) && $row['limit_value'] === null) {
                $role->permissions()->where('page_key', $pageKey)->delete();
                continue;
            }

            RolePermission::updateOrCreate(
                ['role_id' => $role->id, 'page_key' => $pageKey],
                $row
            );
            $changed++;
        }

        AuditLogger::record('update', $role, new: ['permissions_granted' => $changed], module: 'security', pageKey: 'A1.3', reason: 'Permission matrix updated');

        return redirect()->route('roles.index')->with('success', "Permissions for {$role->name} saved.");
    }

    /** Users holding this role as primary or additional. */
    protected function usersCount(Role $role): int
    {
        return User::query()
            ->where(fn ($q) => $q->where('primary_role_id', $role->id)
                ->orWhereHas('roles', fn ($r) => $r->where('roles.id', $role->id)))
            ->count();
    }
}
