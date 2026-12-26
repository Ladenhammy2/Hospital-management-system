import { useForm } from '@inertiajs/react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { FormField } from '@/src/components/ui/forms';
import { Checkbox, Input, Textarea } from '@/src/components/ui/inputs';



// §3.2 phase-2 — hints state where the scope actually bites today;
// per-surface rollout continues (the consultation lane enforces
// own/department now; other surfaces fall back to the branch floor).
const SCOPE_HINTS = {
    own: 'Their own records — on the consultation lane, only visits routed to their doctor profile.',
    department: 'Their departments\u2019 records — on the consultation lane, their profile + the pool + doctors in their department access.',
    facility: 'Records within their assigned branch — the standard ceiling (default).',
    all: 'Widest ceiling — equals facility on per-branch surfaces; cross-facility views are phase-2 work.',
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
            <form onSubmit={submit} className="space-y-6">
                <Section title={<>Role details {role?.is_system && <Badge variant="secondary">system-predefined</Badge>}</>}>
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
                            <SearchableSelect
                                value={form.data.data_scope}
                                onChange={(v) => form.setData('data_scope', v)}
                                options={scopes}
                            />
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
                            <Checkbox
                                checked={form.data.requires_mfa}
                                onChange={(e) => form.setData('requires_mfa', e.target.checked)}
                            />
                            Require two-factor authentication
                        </label>
                        <label className="flex items-center gap-2 rounded-md border px-3 py-2 text-sm">
                            <Checkbox
                                checked={form.data.active}
                                onChange={(e) => form.setData('active', e.target.checked)}
                            />
                            Active
                        </label>
                    </div>
                </Section>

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
