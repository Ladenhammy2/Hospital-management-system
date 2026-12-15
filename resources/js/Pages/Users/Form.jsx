import { useForm } from '@inertiajs/react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Button } from '@/src/components/ui/buttons';
import { FormField } from '@/src/components/ui/forms';
import { Input } from '@/src/components/ui/inputs';
import { cn } from '@/src/lib/utils';

const selectClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-sm transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50';

function CheckboxGrid({ options, values, onToggle, disabledIds = [] }) {
    return (
        <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
            {options.map((o) => (
                <label
                    key={o.id}
                    className={cn(
                        'flex items-center gap-2 rounded-md border px-3 py-2 text-sm',
                        disabledIds.includes(o.id) && 'opacity-50'
                    )}
                >
                    <input
                        type="checkbox"
                        className="h-4 w-4 rounded border-input text-[#0d6b58] focus:ring-[#0d6b58]"
                        checked={values.includes(o.id)}
                        disabled={disabledIds.includes(o.id)}
                        onChange={() => onToggle(o.id)}
                    />
                    {o.name}
                </label>
            ))}
        </div>
    );
}

/** A1.1 — create/edit a login account (shared form, `user` null = create). */
export default function Form({ user, roleOptions, branchOptions, departmentOptions }) {
    const editing = Boolean(user);
    const form = useForm({
        name: user?.name ?? '',
        username: user?.username ?? '',
        email: user?.email ?? '',
        phone: user?.phone ?? '',
        password: '',
        password_confirmation: '',
        primary_role_id: user?.primary_role_id ?? '',
        role_ids: user?.role_ids ?? [],
        branch_id: user?.branch_id ?? '',
        facility_ids: user?.facility_ids ?? [],
        department_ids: user?.department_ids ?? [],
        status: user?.status ?? 'active',
        valid_from: user?.valid_from ?? '',
        valid_to: user?.valid_to ?? '',
    });

    const toggle = (field, id) =>
        form.setData(
            field,
            form.data[field].includes(id)
                ? form.data[field].filter((v) => v !== id)
                : [...form.data[field], id]
        );

    const submit = (e) => {
        e.preventDefault();
        if (editing) {
            form.put(route('users.update', user.id));
        } else {
            form.post(route('users.store'));
        }
    };

    const selectedRole = roleOptions.find((r) => r.id === Number(form.data.primary_role_id));

    return (
        <AppLayout
            title={editing ? `Edit ${user.name}` : 'New user'}
            description={
                editing
                    ? 'Update account details, roles and access.'
                    : 'Create a login account. The user must change the temporary password on first sign-in.'
            }
            breadcrumbs={[{ label: 'Users', href: route('users.index') }]}
        >
            <form onSubmit={submit} className="max-w-3xl space-y-6">
                <section className="rounded-lg border bg-white p-6 shadow-sm">
                    <h2 className="mb-4 text-sm font-semibold">Account</h2>
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <FormField label="Full name" required error={form.errors.name}>
                            <Input
                                value={form.data.name}
                                onChange={(e) => form.setData('name', e.target.value)}
                            />
                        </FormField>
                        <FormField label="Username" required error={form.errors.username} hint="4–30 chars, letters/digits/dashes">
                            <Input
                                value={form.data.username}
                                onChange={(e) => form.setData('username', e.target.value)}
                            />
                        </FormField>
                        <FormField label="Email" required error={form.errors.email}>
                            <Input
                                type="email"
                                value={form.data.email}
                                onChange={(e) => form.setData('email', e.target.value)}
                            />
                        </FormField>
                        <FormField label="Phone" error={form.errors.phone}>
                            <Input
                                value={form.data.phone}
                                onChange={(e) => form.setData('phone', e.target.value)}
                            />
                        </FormField>
                    </div>
                </section>

                <section className="rounded-lg border bg-white p-6 shadow-sm">
                    <h2 className="mb-4 text-sm font-semibold">Security</h2>
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <FormField
                            label={editing ? 'New password' : 'Temporary password'}
                            required={!editing}
                            error={form.errors.password}
                            hint={editing ? 'Leave blank to keep the current password.' : 'User must change it on first sign-in.'}
                        >
                            <Input
                                type="password"
                                autoComplete="new-password"
                                value={form.data.password}
                                onChange={(e) => form.setData('password', e.target.value)}
                            />
                        </FormField>
                        <FormField label="Confirm password" required={!editing} error={form.errors.password_confirmation}>
                            <Input
                                type="password"
                                autoComplete="new-password"
                                value={form.data.password_confirmation}
                                onChange={(e) => form.setData('password_confirmation', e.target.value)}
                            />
                        </FormField>
                        <FormField label="Status" required error={form.errors.status}>
                            <select
                                className={selectClass}
                                value={form.data.status}
                                onChange={(e) => form.setData('status', e.target.value)}
                            >
                                <option value="active">Active</option>
                                <option value="suspended">Suspended</option>
                            </select>
                        </FormField>
                        <div className="grid grid-cols-2 gap-4">
                            <FormField label="Valid from" error={form.errors.valid_from}>
                                <Input
                                    type="date"
                                    value={form.data.valid_from}
                                    onChange={(e) => form.setData('valid_from', e.target.value)}
                                />
                            </FormField>
                            <FormField label="Valid to" error={form.errors.valid_to}>
                                <Input
                                    type="date"
                                    value={form.data.valid_to}
                                    onChange={(e) => form.setData('valid_to', e.target.value)}
                                />
                            </FormField>
                        </div>
                    </div>
                </section>

                <section className="rounded-lg border bg-white p-6 shadow-sm">
                    <h2 className="mb-4 text-sm font-semibold">Access</h2>
                    <div className="space-y-4">
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <FormField label="Primary role" required error={form.errors.primary_role_id}
                                hint={selectedRole?.requires_mfa ? 'This role requires two-factor authentication.' : undefined}
                            >
                                <select
                                    className={selectClass}
                                    value={form.data.primary_role_id}
                                    onChange={(e) => form.setData('primary_role_id', e.target.value)}
                                >
                                    <option value="">Select role…</option>
                                    {roleOptions.map((r) => (
                                        <option key={r.id} value={r.id}>
                                            {r.name} ({r.data_scope})
                                        </option>
                                    ))}
                                </select>
                            </FormField>
                            <FormField label="Home branch" required error={form.errors.branch_id}>
                                <select
                                    className={selectClass}
                                    value={form.data.branch_id}
                                    onChange={(e) => form.setData('branch_id', e.target.value)}
                                >
                                    <option value="">Select branch…</option>
                                    {branchOptions.map((b) => (
                                        <option key={b.id} value={b.id}>{b.name}</option>
                                    ))}
                                </select>
                            </FormField>
                        </div>
                        <FormField label="Additional roles" error={form.errors.role_ids}>
                            <CheckboxGrid
                                options={roleOptions}
                                values={form.data.role_ids}
                                onToggle={(id) => toggle('role_ids', id)}
                            />
                        </FormField>
                        <FormField
                            label="Facility access"
                            error={form.errors.facility_ids}
                            hint="Branches the account may work in. Home branch is always included."
                        >
                            <CheckboxGrid
                                options={branchOptions}
                                values={form.data.facility_ids}
                                onToggle={(id) => toggle('facility_ids', id)}
                            />
                        </FormField>
                        <FormField
                            label="Department access"
                            error={form.errors.department_ids}
                            hint="Limits worklists for department-scoped roles."
                        >
                            <CheckboxGrid
                                options={departmentOptions}
                                values={form.data.department_ids}
                                onToggle={(id) => toggle('department_ids', id)}
                            />
                        </FormField>
                    </div>
                </section>

                <div className="flex items-center gap-3">
                    <Button type="submit" disabled={form.processing}>
                        {editing ? 'Save changes' : 'Create user'}
                    </Button>
                    <Button type="button" variant="outline" onClick={() => history.back()}>
                        Cancel
                    </Button>
                </div>
            </form>
        </AppLayout>
    );
}
