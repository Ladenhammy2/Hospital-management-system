import { useForm } from '@inertiajs/react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { Button } from '@/src/components/ui/buttons';
import { FormField } from '@/src/components/ui/forms';
import { Checkbox, DatePicker, Input } from '@/src/components/ui/inputs';
import { cn } from '@/src/lib/utils';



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
                    <Checkbox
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
export default function Form({ user, roleOptions, branchOptions, departmentOptions, storeOptions = [], modalityOptions = [], labSectionOptions = [] }) {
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
        store_ids: user?.store_ids ?? [],
        imaging_modality_ids: user?.imaging_modality_ids ?? [],
        lab_section_ids: user?.lab_section_ids ?? [],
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
            <form onSubmit={submit} className="space-y-6">
                <Section title="Account">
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
                </Section>

                <Section title="Security">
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
                            <SearchableSelect
                                value={form.data.status}
                                onChange={(v) => form.setData('status', v)}
                                options={[['active', 'Active'], ['suspended', 'Suspended']]}
                            />
                        </FormField>
                        <div className="grid grid-cols-2 gap-4">
                            <FormField label="Valid from" error={form.errors.valid_from}>
                                <DatePicker clearable value={form.data.valid_from}
                                    onChange={(d) => form.setData('valid_from', d)} />
                            </FormField>
                            <FormField label="Valid to" error={form.errors.valid_to}>
                                <DatePicker clearable value={form.data.valid_to}
                                    onChange={(d) => form.setData('valid_to', d)} />
                            </FormField>
                        </div>
                    </div>
                </Section>

                <Section title="Access">
                    <div className="space-y-4">
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <FormField label="Primary role" required error={form.errors.primary_role_id}
                                hint={selectedRole?.requires_mfa ? 'This role requires two-factor authentication.' : undefined}
                            >
                                <SearchableSelect
                                    value={form.data.primary_role_id}
                                    onChange={(v) => form.setData('primary_role_id', v)}
                                    options={roleOptions.map((r) => ({ value: r.id, label: `${r.name} (${r.data_scope})` }))}
                                    placeholder="Select role…"
                                />
                            </FormField>
                            <FormField label="Home branch" required error={form.errors.branch_id}>
                                <SearchableSelect
                                    value={form.data.branch_id}
                                    onChange={(v) => form.setData('branch_id', v)}
                                    options={branchOptions}
                                    placeholder="Select branch…"
                                />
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
                        <FormField
                            label="Store access (I-9)"
                            error={form.errors.store_ids}
                            hint="Stock/dispense actions are allowed ONLY on assigned stores — an empty list means no stock access at all (strict)."
                        >
                            {storeOptions.length === 0 ? (
                                <p className="text-sm text-muted-foreground">No stores configured — create them under Masters → Stores / Locations.</p>
                            ) : (
                                <CheckboxGrid
                                    options={storeOptions}
                                    values={form.data.store_ids}
                                    onToggle={(id) => toggle('store_ids', id)}
                                />
                            )}
                        </FormField>
                        <FormField
                            label="Modality access (S-9)"
                            error={form.errors.imaging_modality_ids}
                            hint="Radiology desk actions (book/drop/perform) are allowed ONLY on assigned modalities once scoping is configured — record-wide roles are exempt."
                        >
                            {modalityOptions.length === 0 ? (
                                <p className="text-sm text-muted-foreground">No modalities configured — create them under Masters → Imaging Modalities.</p>
                            ) : (
                                <CheckboxGrid
                                    options={modalityOptions}
                                    values={form.data.imaging_modality_ids}
                                    onToggle={(id) => toggle('imaging_modality_ids', id)}
                                />
                            )}
                        </FormField>
                        <FormField
                            label="Lab section access (§3.2)"
                            error={form.errors.lab_section_ids}
                            hint="Lab bench actions (collect/receive/enter/verify) are allowed ONLY on assigned sections once scoping is configured — record-wide roles are exempt."
                        >
                            {labSectionOptions.length === 0 ? (
                                <p className="text-sm text-muted-foreground">No lab sections configured — create them under Masters → Lab Sections.</p>
                            ) : (
                                <CheckboxGrid
                                    options={labSectionOptions}
                                    values={form.data.lab_section_ids}
                                    onToggle={(id) => toggle('lab_section_ids', id)}
                                />
                            )}
                        </FormField>
                    </div>
                </Section>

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
