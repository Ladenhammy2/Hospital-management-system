import { useState } from 'react';
import { useForm } from '@inertiajs/react';
import { Pencil, Plus, Power, Trash2 } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { Badge } from '@/src/components/ui/badges';
import { ActionButton, Button } from '@/src/components/ui/buttons';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { FormField } from '@/src/components/ui/forms';
import { Checkbox, Input } from '@/src/components/ui/inputs';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { usePermissions } from '@/src/hooks/use-permissions';
import { url } from '@/src/lib/url';

const emptyRow = {
    sponsor_id: '', name: '', copay_pct: '', coverage_limit: '',
    covers_categories: [], description: '', facility_ids: [], active: true,
};

/** A9.18 — insurance plans: the product layer under a sponsor. A
 *  coverage link (B1.8) enrols on a plan; plan defaults cascade
 *  where the member row leaves its own fields blank. */
export default function InsurancePlans({ rows, sponsorOptions, categoryOptions, facilityOptions }) {
    const { can } = usePermissions();
    const canCreate = can('A9.18.create');
    const canEdit = can('A9.18.edit');
    const canVoid = can('A9.18.void');
    const [dialog, setDialog] = useState(false);
    const [editing, setEditing] = useState(null);

    const form = useForm({ ...emptyRow });

    const openAdd = () => { setEditing(null); form.setData({ ...emptyRow }); form.clearErrors(); setDialog(true); };
    const openEdit = (r) => {
        setEditing(r);
        form.setData({
            sponsor_id: r.sponsor_id ?? '',
            name: r.name,
            copay_pct: r.copay_pct ?? '',
            coverage_limit: r.coverage_limit ?? '',
            covers_categories: r.covers_categories ?? [],
            description: r.description ?? '',
            facility_ids: r.facility_ids ?? [],
            active: r.active,
        });
        form.clearErrors();
        setDialog(true);
    };

    const submit = () => {
        const data = {
            ...form.data,
            copay_pct: form.data.copay_pct === '' ? null : parseFloat(form.data.copay_pct),
            coverage_limit: form.data.coverage_limit === '' ? null : parseFloat(form.data.coverage_limit),
        };
        if (editing) {
            form.transform(() => data).put(url(`masters/insurance-plans/${editing.id}`), {
                preserveScroll: true, onSuccess: () => setDialog(false),
            });
        } else {
            form.transform(() => data).post(url('masters/insurance-plans'), {
                preserveScroll: true, onSuccess: () => setDialog(false),
            });
        }
    };

    const toggle = (r) => form.transform(() => ({}))
        .patch(url(`masters/insurance-plans/${r.id}/status`), { preserveScroll: true });
    const destroy = (r) => form.transform(() => ({}))
        .delete(url(`masters/insurance-plans/${r.id}`), { preserveScroll: true });

    const toggleIn = (key, id) => form.setData(key,
        form.data[key].includes(id) ? form.data[key].filter((x) => x !== id) : [...form.data[key], id]);

    const columns = [
        { accessorKey: 'code', header: 'Code', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}</span> },
        { accessorKey: 'name', header: 'Plan' },
        { accessorKey: 'sponsor', header: 'Insurer', cell: ({ row }) => (
            <span>{row.original.sponsor} {!row.original.sponsor_active && <Badge variant="secondary">off</Badge>}</span>
        ) },
        { accessorKey: 'copay_pct', header: 'Co-pay', cell: ({ getValue }) => getValue() === null ? '—' : `${getValue()}%` },
        { accessorKey: 'coverage_limit', header: 'Benefit cap', cell: ({ getValue }) => getValue() === null ? '—' : <MoneyDisplay amount={getValue()} /> },
        { accessorKey: 'covers_label', header: 'Pays for' },
        { accessorKey: 'members', header: 'Members' },
        {
            accessorKey: 'active', header: 'Status',
            cell: ({ row }) => row.original.deleted
                ? <Badge variant="secondary">removed</Badge>
                : <Badge variant={row.original.active ? 'success' : 'secondary'}>{row.original.active ? 'active' : 'off'}</Badge>,
        },
        ...((canEdit || canVoid) ? [{
            id: 'actions', header: '',
            cell: ({ row }) => row.original.deleted ? null : (
                <div className="flex justify-end gap-1">
                    {canEdit && (
                        <>
                            <ActionButton size="sm" variant="ghost" onClick={() => openEdit(row.original)}><Pencil className="h-4 w-4" /></ActionButton>
                            <ActionButton size="sm" variant="ghost" onClick={() => toggle(row.original)}><Power className="h-4 w-4" /></ActionButton>
                        </>
                    )}
                    {canVoid && (
                        <ActionButton size="sm" variant="ghost" onClick={() => destroy(row.original)}><Trash2 className="h-4 w-4 text-red-600" /></ActionButton>
                    )}
                </div>
            ),
        }] : []),
    ];

    return (
        <AppLayout
            title="Insurance Plans"
            description="A9.18 — the products each insurer sells. Coverage links enrol on a plan; blank member fields inherit the plan's co-pay, cap and covered categories."
            breadcrumbs={[{ label: 'Masters' }, { label: 'Insurance plans' }]}
        >
            <Section title="Plans" description="Plan names may repeat across insurers — never within one insurer."
                actions={canCreate && <Button size="sm" onClick={openAdd}><Plus className="h-4 w-4" /> Add plan</Button>}>
                <DataTable columns={columns} data={rows} pageSize={15}
                    searchPlaceholder="Search plans…"
                    empty={{ title: 'No insurance plans', description: 'Add the products insurers offer so coverage links can enrol on them.' }} />
            </Section>

            <Dialog open={dialog} onOpenChange={setDialog}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{editing ? 'Edit' : 'Add'} insurance plan</DialogTitle>
                        <DialogDescription>The code auto-allocates on save (D-10).</DialogDescription>
                    </DialogHeader>
                    <FormField label="Insurer" required error={form.errors.sponsor_id}>
                        <SearchableSelect value={form.data.sponsor_id}
                            onChange={(v) => form.setData('sponsor_id', v)}
                            options={sponsorOptions.map((s) => ({ value: s.id, label: `${s.name} (${s.sponsor_type})` }))}
                            placeholder="— sponsor —" />
                    </FormField>
                    <FormField label="Plan name" required error={form.errors.name}>
                        <Input value={form.data.name} maxLength={100}
                            onChange={(e) => form.setData('name', e.target.value)} />
                    </FormField>
                    <div className="grid grid-cols-2 gap-3">
                        <FormField label="Co-pay %" error={form.errors.copay_pct}>
                            <Input type="number" step="any" min="0" max="100" value={form.data.copay_pct}
                                placeholder="Member override wins"
                                onChange={(e) => form.setData('copay_pct', e.target.value)} />
                        </FormField>
                        <FormField label="Benefit cap" error={form.errors.coverage_limit}>
                            <Input type="number" step="any" min="0" value={form.data.coverage_limit}
                                placeholder="No cap"
                                onChange={(e) => form.setData('coverage_limit', e.target.value)} />
                        </FormField>
                    </div>
                    <FormField label="Pays for (leave empty = all categories)" error={form.errors.covers_categories}>
                        <div className="flex flex-wrap gap-3 rounded-md border p-3">
                            {categoryOptions.length === 0 && <span className="text-sm text-gray-500">No service categories configured.</span>}
                            {categoryOptions.map((c) => (
                                <label key={c.id} className="flex items-center gap-1.5 text-sm">
                                    <Checkbox checked={form.data.covers_categories.includes(c.id)}
                                        onChange={() => toggleIn('covers_categories', c.id)} />
                                    {c.name}
                                </label>
                            ))}
                        </div>
                    </FormField>
                    <FormField label="Facilities (leave empty = all)" error={form.errors.facility_ids}>
                        <div className="flex flex-wrap gap-3 rounded-md border p-3">
                            {facilityOptions.map((b) => (
                                <label key={b.id} className="flex items-center gap-1.5 text-sm">
                                    <Checkbox checked={form.data.facility_ids.includes(b.id)}
                                        onChange={() => toggleIn('facility_ids', b.id)} />
                                    {b.name}
                                </label>
                            ))}
                        </div>
                    </FormField>
                    <FormField label="Notes" error={form.errors.description}>
                        <Input value={form.data.description} maxLength={1000}
                            onChange={(e) => form.setData('description', e.target.value)} />
                    </FormField>
                    <FormField error={form.errors.active}>
                        <label className="flex items-center gap-2 text-sm">
                            <Checkbox checked={form.data.active}
                                onChange={(e) => form.setData('active', e.target.checked)} />
                            Active
                        </label>
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setDialog(false)}>Cancel</Button>
                        <Button onClick={submit} disabled={!form.data.sponsor_id || !form.data.name.trim()}>
                            {editing ? 'Save' : 'Add'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
