<?php

namespace App\Http\Controllers;

use App\Http\Requests\UserStoreRequest;
use App\Http\Requests\UserUpdateRequest;
use App\Models\Branch;
use App\Models\Department;
use App\Models\PasswordHistory;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A1.1 — Users. Admins create and manage login accounts; the public
 * register page is intentionally removed. Every action is gated by
 * the permission matrix and written to the hash-chained audit trail.
 */
class UserController extends Controller
{
    /** Resolve the target through the tenant scopes INSIDE the method —
     *  implicit route binding runs before ResolveTenantContext, so a
     *  cross-facility/tenant id could bind unscoped. 404, never 403 (S-5). */
    protected function findUser(mixed $id, bool $withTrashed = false): User
    {
        return ($withTrashed ? User::withTrashed() : User::query())->findOrFail($id);
    }

    public function index(): Response
    {
        $users = User::withTrashed()
            ->with(['primaryRole:id,name', 'roles:id,name', 'branch:id,name'])
            ->orderBy('name')
            ->get()
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'username' => $u->username,
                'email' => $u->email,
                'branch' => $u->branch?->name,
                'primary_role' => $u->primaryRole?->name,
                'roles' => $u->roles->pluck('name')->all(),
                'status' => $u->status,
                'locked' => $u->isLockedOut(),
                'is_admin' => ($u->primaryRole?->active && $u->primaryRole->isAdministrator())
                    || $u->roles->contains(fn ($r) => $r->active && $r->isAdministrator()),
                'mfa_enabled' => $u->mfaEnabled(),
                'last_login_at' => $u->last_login_at?->toIso8601String(),
                'deleted_at' => $u->deleted_at?->toIso8601String(),
            ]);

        return Inertia::render('Users/Index', ['users' => $users]);
    }

    public function create(): Response
    {
        return Inertia::render('Users/Form', array_merge($this->formProps(), [
            'user' => null,
        ]));
    }

    public function store(UserStoreRequest $request): RedirectResponse
    {
        $data = $request->validated();

        $user = new User;
        $user->fill([
            'name' => $data['name'],
            'username' => $data['username'],
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
            'password' => $data['password'],
            'branch_id' => $data['branch_id'],
        ]);
        $user->forceFill([
            'primary_role_id' => $data['primary_role_id'],
            'status' => $data['status'],
            'valid_from' => $data['valid_from'] ?? null,
            'valid_to' => $data['valid_to'] ?? null,
            'must_change_password' => true,
            'password_changed_at' => now(),
        ])->save();

        $user->roles()->sync($data['role_ids'] ?? []);
        $user->facilities()->sync($data['facility_ids'] ?? [$data['branch_id']]);
        $user->departmentAccess()->sync($data['department_ids'] ?? []);
        $user->assignedStores()->sync($data['store_ids'] ?? []); // I-9
        $user->assignedModalities()->sync($data['imaging_modality_ids'] ?? []); // S-9 radiology
        $user->assignedLabSections()->sync($data['lab_section_ids'] ?? []); // §3.2 phase-2

        // Administrators hold every assignable target by default.
        \App\Support\AdminAccess::grantAll($user);

        PasswordHistory::create(['user_id' => $user->id, 'password' => $user->password]);

        AuditLogger::record('create', $user, new: $user->only([
            'name', 'username', 'email', 'status', 'primary_role_id', 'branch_id',
        ]) + ['facility_ids' => $user->facilities()->pluck('branches.id')->all(),
            'department_ids' => $user->departmentAccess()->pluck('departments.id')->all(),
            'store_ids' => $user->assignedStores()->pluck('stores.id')->all(),
            'imaging_modality_ids' => $user->assignedModalities()->pluck('imaging_modalities.id')->all(),
            'lab_section_ids' => $user->assignedLabSections()->pluck('lab_sections.id')->all()],
            module: 'security', pageKey: 'A1.1');

        return redirect()->route('users.index')->with('success', "User {$user->name} created.");
    }

    public function edit($id): Response
    {
        $user = $this->findUser($id);
        $this->guardAdminTarget($user);

        $user->load(['roles:id', 'facilities:id', 'departmentAccess:id', 'assignedStores:id', 'assignedModalities:id', 'assignedLabSections:id']);

        return Inertia::render('Users/Form', array_merge($this->formProps(), [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'email' => $user->email,
                'phone' => $user->phone,
                'primary_role_id' => $user->primary_role_id,
                'role_ids' => $user->roles->pluck('id')->all(),
                'branch_id' => $user->branch_id,
                'facility_ids' => $user->facilities->pluck('id')->all(),
                'department_ids' => $user->departmentAccess->pluck('id')->all(),
                'store_ids' => $user->assignedStores->pluck('id')->all(),
                'imaging_modality_ids' => $user->assignedModalities->pluck('id')->all(),
                'lab_section_ids' => $user->assignedLabSections->pluck('id')->all(),
                'status' => $user->status,
                'valid_from' => $user->valid_from?->toDateString(),
                'valid_to' => $user->valid_to?->toDateString(),
            ],
        ]));
    }

    public function update(UserUpdateRequest $request, $id): RedirectResponse
    {
        $user = $this->findUser($id);
        $this->guardAdminTarget($user);

        $data = $request->validated();

        if ($user->id === $request->user()->id && $data['status'] === User::STATUS_SUSPENDED) {
            return back()->withErrors(['status' => 'You cannot suspend your own account.']);
        }

        $old = $user->only(['name', 'username', 'email', 'phone', 'status', 'primary_role_id', 'branch_id'])
            + ['facility_ids' => $user->facilities()->pluck('branches.id')->all(),
                'department_ids' => $user->departmentAccess()->pluck('departments.id')->all(),
                'store_ids' => $user->assignedStores()->pluck('stores.id')->all(), // I-9 / Z-6
                'imaging_modality_ids' => $user->assignedModalities()->pluck('imaging_modalities.id')->all(),
                    'lab_section_ids' => $user->assignedLabSections()->pluck('lab_sections.id')->all()];

        $user->fill([
            'name' => $data['name'],
            'username' => $data['username'],
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
            'branch_id' => $data['branch_id'],
        ]);
        $user->forceFill([
            'primary_role_id' => $data['primary_role_id'],
            'status' => $data['status'],
            'valid_from' => $data['valid_from'] ?? null,
            'valid_to' => $data['valid_to'] ?? null,
        ]);

        if ($data['status'] === User::STATUS_ACTIVE) {
            $user->locked_until = null;
            $user->failed_attempts = 0;
        }

        if (! empty($data['password'])) {
            PasswordHistory::create(['user_id' => $user->id, 'password' => $user->password]);
            $user->password = $data['password'];
            $user->must_change_password = true;
            $user->password_changed_at = now();
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }

        $user->save();

        $user->roles()->sync($data['role_ids'] ?? []);
        $user->facilities()->sync($data['facility_ids'] ?? [$data['branch_id']]);
        $user->departmentAccess()->sync($data['department_ids'] ?? []);
        $user->assignedStores()->sync($data['store_ids'] ?? []); // I-9
        $user->assignedModalities()->sync($data['imaging_modality_ids'] ?? []); // S-9 radiology
        $user->assignedLabSections()->sync($data['lab_section_ids'] ?? []); // §3.2 phase-2

        // Administrators hold every assignable target by default —
        // re-grants keep admin membership complete even if the form
        // unticked rows.
        \App\Support\AdminAccess::grantAll($user);

        AuditLogger::record('update', $user, old: $old,
            new: $user->only(array_keys(array_diff_key($old, ['facility_ids' => 1, 'department_ids' => 1, 'store_ids' => 1, 'imaging_modality_ids' => 1])))
                + ['facility_ids' => $user->facilities()->pluck('branches.id')->all(),
                    'department_ids' => $user->departmentAccess()->pluck('departments.id')->all(),
                    'store_ids' => $user->assignedStores()->pluck('stores.id')->all(),
                    'imaging_modality_ids' => $user->assignedModalities()->pluck('imaging_modalities.id')->all(),
            'lab_section_ids' => $user->assignedLabSections()->pluck('lab_sections.id')->all()],
            module: 'security', pageKey: 'A1.1');

        return redirect()->route('users.index')->with('success', "User {$user->name} updated.");
    }

    public function updateStatus($id): RedirectResponse
    {
        $actor = request()->user();
        $user = $this->findUser($id);
        $this->guardAdminTarget($user);

        if ($user->id === $actor->id) {
            return back()->withErrors(['status' => 'You cannot change your own status.']);
        }

        $old = $user->status;
        $new = $user->status === User::STATUS_ACTIVE ? User::STATUS_SUSPENDED : User::STATUS_ACTIVE;
        $user->forceFill([
            'status' => $new,
            'locked_until' => $new === User::STATUS_ACTIVE ? null : $user->locked_until,
            'failed_attempts' => $new === User::STATUS_ACTIVE ? 0 : $user->failed_attempts,
        ])->save();

        if ($new === User::STATUS_SUSPENDED) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }

        AuditLogger::record('update', $user, old: ['status' => $old], new: ['status' => $new], module: 'security', pageKey: 'A1.1', reason: 'Status toggled');

        return back()->with('success', "User {$user->name} {$new}.");
    }

    public function show($id): Response
    {
        $user = $this->findUser($id);
        $user->load(['primaryRole:id,name,data_scope', 'roles:id,name', 'branch:id,name', 'facilities:id,name', 'departmentAccess:id,name']);

        return Inertia::render('Users/Show', [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'email' => $user->email,
                'phone' => $user->phone,
                'status' => $user->status,
                'locked' => $user->isLockedOut(),
                'is_admin' => $user->isAdministrator(),
                'mfa_enabled' => $user->mfaEnabled(),
                'must_change_password' => (bool) $user->must_change_password,
                'primary_role' => $user->primaryRole?->name,
                'data_scope' => $user->primaryRole?->data_scope,
                'roles' => $user->roles->pluck('name')->all(),
                'branch' => $user->branch?->name,
                'facilities' => $user->facilities->pluck('name')->all(),
                'departments' => $user->departmentAccess->pluck('name')->all(),
                'valid_from' => $user->valid_from?->toDateString(),
                'valid_to' => $user->valid_to?->toDateString(),
                'last_login_at' => $user->last_login_at?->toIso8601String(),
                'last_login_ip' => $user->last_login_ip ?? null,
                'password_changed_at' => $user->password_changed_at?->toIso8601String(),
                'created_at' => $user->created_at?->toIso8601String(),
            ],
        ]);
    }

    /**
     * Soft delete — the row stays for audit/history integrity, sessions are
     * revoked, and the global scope hides it from lookups and login.
     */
    public function destroy($id): RedirectResponse
    {
        $actor = request()->user();
        $user = $this->findUser($id);
        $this->guardAdminTarget($user);

        if ($user->id === $actor->id) {
            return back()->withErrors(['delete' => 'You cannot delete your own account.']);
        }

        $user->delete();
        DB::table('sessions')->where('user_id', $user->id)->delete();

        AuditLogger::record('delete', $user, old: $user->only(['name', 'username', 'email', 'status']), module: 'security', pageKey: 'A1.1');

        return redirect()->route('users.index')->with('success', "User {$user->name} deleted.");
    }

    public function restore($id): RedirectResponse
    {
        $user = $this->findUser($id, withTrashed: true);
        $this->guardAdminTarget($user);

        $user->restore();

        AuditLogger::record('update', $user, new: ['deleted_at' => null], module: 'security', pageKey: 'A1.1', reason: 'User restored');

        return back()->with('success', "User {$user->name} restored.");
    }

    /**
     * Non-Administrators may never modify an Administrator's account —
     * no password resets, suspensions, deletes or restores.
     */
    protected function guardAdminTarget(User $target): void
    {
        if ($target->isAdministrator() && ! request()->user()->isAdministrator()) {
            AuditLogger::record('denied', $target, module: 'security', pageKey: 'A1.1', reason: 'Attempted to modify an Administrator account');
            abort(403);
        }
    }

    /** Select lists for the create/edit form. */
    protected function formProps(): array
    {
        return [
            'roleOptions' => Role::query()->where('active', true)->orderBy('name')
                ->when(! request()->user()->isAdministrator(), fn ($q) => $q->where(fn ($s) => $s->where('is_system', false)->orWhere('name', '!=', 'Administrator')))
                ->get(['id', 'name', 'data_scope', 'requires_mfa'])
                ->map(fn (Role $r) => [
                    'id' => $r->id, 'name' => $r->name,
                    'data_scope' => $r->data_scope, 'requires_mfa' => $r->requires_mfa,
                ]),
            'branchOptions' => Branch::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            // A2.1 — departments operate company-wide; the facilities
            // pivot narrows which ones a facility's staff can join.
            'departmentOptions' => Department::query()->forBranch(TenantContext::branchId())
                ->where('active', true)->orderBy('name')->get(['id', 'name']),
            // I-9 — store access assigns stock/dispense rights per store.
            'storeOptions' => Store::query()->where('active', true)
                ->orderBy('display_order')->orderBy('name')
                ->get(['id', 'name', 'code', 'store_type'])
                ->map(fn (Store $s) => ['id' => $s->id, 'name' => "{$s->name} ({$s->typeLabel()})"]),
            // S-9 radiology — modality access scopes the desk verbs.
            'modalityOptions' => \App\Models\ImagingModality::query()->where('active', true)
                ->orderBy('display_order')->orderBy('name')->get(['id', 'name']),
            // §3.2 phase-2 — lab-section access scopes the bench verbs.
            'labSectionOptions' => \App\Models\LabSection::query()->where('active', true)
                ->orderBy('display_order')->orderBy('name')->get(['id', 'name']),
        ];
    }
}
