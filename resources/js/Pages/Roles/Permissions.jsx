import { useMemo } from 'react';
import { useForm } from '@inertiajs/react';
import { ShieldCheck } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { Input } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { cn } from '@/src/lib/utils';

const CAPS = ['view', 'create', 'edit', 'void', 'approve', 'export'];
const EMPTY = { view: false, create: false, edit: false, void: false, approve: false, export: false, limit: null };

/**
 * A1.3 — permission matrix for one role. Pages come from the
 * system registry only; rows left fully unchecked are removed
 * server-side on save.
 */
export default function Permissions({ role, sections, matrix }) {
    const { can } = usePermissions();
    const editable = can('A1.3.edit');

    const initial = useMemo(() => {
        const m = {};
        sections.forEach((s) =>
            s.pages.forEach((p) => {
                m[p.key] = { ...EMPTY, ...(matrix?.[p.key] ?? {}) };
            })
        );
        return m;
    }, [sections, matrix]);

    const form = useForm({ permissions: initial });

    const setCap = (pageKey, cap, value) =>
        form.setData('permissions', {
            ...form.data.permissions,
            [pageKey]: { ...form.data.permissions[pageKey], [cap]: value },
        });

    const setLimit = (pageKey, value) =>
        form.setData('permissions', {
            ...form.data.permissions,
            [pageKey]: { ...form.data.permissions[pageKey], limit: value === '' ? null : value },
        });

    const toggleColumn = (section, cap) => {
        const allOn = section.pages.every((p) => form.data.permissions[p.key]?.[cap]);
        const next = { ...form.data.permissions };
        section.pages.forEach((p) => {
            next[p.key] = { ...next[p.key], [cap]: !allOn };
        });
        form.setData('permissions', next);
    };

    const submit = (e) => {
        e.preventDefault();
        form.put(route('roles.permissions.update', role.id));
    };

    return (
        <AppLayout
            title={`Permissions — ${role.name}`}
            description={`Page capabilities for the ${role.name} role. Unchecked rows are removed on save.`}
            breadcrumbs={[
                { label: 'Roles', href: route('roles.index') },
                { label: role.name },
            ]}
            actions={
                <div className="flex items-center gap-2">
                    {role.is_system && <Badge variant="secondary">system-predefined</Badge>}
                    {role.requires_mfa && <Badge variant="warning" className="gap-1"><ShieldCheck className="h-3 w-3" /> MFA required</Badge>}
                    {editable && (
                        <Button onClick={submit} disabled={form.processing}>
                            Save permissions
                        </Button>
                    )}
                </div>
            }
        >
            <form onSubmit={submit} className="space-y-6">
                {sections.map((section) => (
                    <section key={section.key} className="rounded-lg border bg-white shadow-sm">
                        <div className="border-b px-4 py-3">
                            <h2 className="text-sm font-semibold">
                                {section.key} — {section.label}
                            </h2>
                        </div>
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b text-left text-xs uppercase tracking-wide text-muted-foreground">
                                        <th className="px-4 py-2 font-medium">Page</th>
                                        {CAPS.map((cap) => (
                                            <th key={cap} className="w-20 px-2 py-2 text-center font-medium">
                                                <label className="inline-flex flex-col items-center gap-1">
                                                    {cap}
                                                    <input
                                                        type="checkbox"
                                                        disabled={!editable}
                                                        className="h-4 w-4 rounded border-input text-[#0d6b58] focus:ring-[#0d6b58]"
                                                        checked={section.pages.every(
                                                            (p) => form.data.permissions[p.key]?.[cap]
                                                        )}
                                                        onChange={() => toggleColumn(section, cap)}
                                                    />
                                                </label>
                                            </th>
                                        ))}
                                        <th className="w-28 px-2 py-2 text-center font-medium">Limit</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {section.pages.map((page) => {
                                        const row = form.data.permissions[page.key] ?? EMPTY;
                                        const granted = CAPS.some((c) => row[c]);
                                        return (
                                            <tr
                                                key={page.key}
                                                className={cn('border-b last:border-0', !granted && 'text-muted-foreground')}
                                            >
                                                <td className="px-4 py-2">
                                                    <span className="font-mono text-xs text-muted-foreground">{page.key}</span>
                                                    <span className="ml-2">{page.label}</span>
                                                </td>
                                                {CAPS.map((cap) => (
                                                    <td key={cap} className="px-2 py-2 text-center">
                                                        <input
                                                            type="checkbox"
                                                            disabled={!editable}
                                                            className="h-4 w-4 rounded border-input text-[#0d6b58] focus:ring-[#0d6b58]"
                                                            checked={Boolean(row[cap])}
                                                            onChange={(e) => setCap(page.key, cap, e.target.checked)}
                                                        />
                                                    </td>
                                                ))}
                                                <td className="px-2 py-1.5">
                                                    <Input
                                                        type="number"
                                                        min="0"
                                                        step="0.01"
                                                        disabled={!editable}
                                                        value={row.limit ?? ''}
                                                        onChange={(e) => setLimit(page.key, e.target.value)}
                                                        className="h-7 w-24 px-2 text-xs"
                                                        placeholder="—"
                                                    />
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    </section>
                ))}

                {editable && (
                    <div className="sticky bottom-4 flex justify-end">
                        <Button type="submit" disabled={form.processing} className="shadow-lg">
                            Save permissions
                        </Button>
                    </div>
                )}
            </form>
        </AppLayout>
    );
}
