import { useForm } from '@inertiajs/react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { FormField } from '@/src/components/ui/forms';
import { Input, Textarea } from '@/src/components/ui/inputs';

const selectClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-sm transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50';

const SCOPE_HINTS = {
    own: 'Only records the user created or owns.',
    department: 'Records within their assigned departments.',
    facility: 'Records within their assigned branches/facilities.',
    all: 'All records in the company.',
};

/** A1.2 — create/edit a role. */
export default function Form({ role, scopes }) {
    const editing = Boolean(role);
    const form = useForm({
        name: role?.name ?? '',
        description: role?.description ?? '',
        data_scope: role?.data_scope ?? 'facility',
        landing_page: role?.landing_page ?? '/dashboard',
        requires_mfa: role?.requires_mfa ?? false,
        active: role?.active ?? true,
    });

    const submit = (e) => {
        e.preventDefault();
        if (editing) {
            form.put(route('roles.update', role.id));
        } else {
            form.post(route('roles.store'));
        }
    };

    return (
        <AppLayout
            title={editing ? `Edit ${role.name}` : 'New role'}
            description="Roles group page permissions and set how much data a user can reach."
            breadcrumbs={[{ label: 'Roles', href: route('roles.index') }]}
        >
            <form onSubmit={submit} className="max-w-2xl space-y-6">
                <section className="rounded-lg border bg-white p-6 shadow-sm">
                    <div className="mb-4 flex items-center gap-2">
                        <h2 className="text-sm font-semibold">Role details</h2>
                        {role?.is_system && <Badge variant="secondary">system-predefined</Badge>}
                    </div>
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <FormField label="Name" required error={form.errors.name}>
                            <Input
                                value={form.data.name}
                                onChange={(e) => form.setData('name', e.target.value)}
                            />
                        </FormField>
                        <FormField label="Data scope" required error={form.errors.data_scope}
                            hint={SCOPE_HINTS[form.data.data_scope]}
                        >
                            <select
                                className={selectClass}
                                value={form.data.data_scope}
                                onChange={(e) => form.setData('data_scope', e.target.value)}
                            >
                                {scopes.map((s) => (
                                    <option key={s} value={s}>{s}</option>
                                ))}
                            </select>
                        </FormField>
                        <FormField
                            label="Landing page"
                            error={form.errors.landing_page}
                            hint="Where users of this role land after sign-in."
                        >
                            <Input
                                value={form.data.landing_page}
                                onChange={(e) => form.setData('landing_page', e.target.value)}
                                placeholder="/dashboard"
                            />
                        </FormField>
                        <FormField label="Description" error={form.errors.description} className="sm:col-span-2">
                            <Textarea
                                rows={2}
                                value={form.data.description}
                                onChange={(e) => form.setData('description', e.target.value)}
                            />
                        </FormField>
                        <label className="flex items-center gap-2 rounded-md border px-3 py-2 text-sm">
                            <input
                                type="checkbox"
                                className="h-4 w-4 rounded border-input text-[#0d6b58] focus:ring-[#0d6b58]"
                                checked={form.data.requires_mfa}
                                onChange={(e) => form.setData('requires_mfa', e.target.checked)}
                            />
                            Require two-factor authentication
                        </label>
                        <label className="flex items-center gap-2 rounded-md border px-3 py-2 text-sm">
                            <input
                                type="checkbox"
                                className="h-4 w-4 rounded border-input text-[#0d6b58] focus:ring-[#0d6b58]"
                                checked={form.data.active}
                                onChange={(e) => form.setData('active', e.target.checked)}
                            />
                            Active
                        </label>
                    </div>
                </section>

                <div className="flex items-center gap-3">
                    <Button type="submit" disabled={form.processing}>
                        {editing ? 'Save changes' : 'Create role'}
                    </Button>
                    <Button type="button" variant="outline" onClick={() => history.back()}>
                        Cancel
                    </Button>
                </div>
            </form>
        </AppLayout>
    );
}
