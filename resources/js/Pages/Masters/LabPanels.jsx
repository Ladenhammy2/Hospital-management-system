import { useState } from 'react';
import { useForm } from '@inertiajs/react';
import { Pencil, Plus, Power, Trash2, X } from 'lucide-react';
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
import { Input } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { url } from '@/src/lib/url';
import { formatCurrency } from '@/src/lib/formatters';

const EMPTY = {
    name: '', lab_section_id: '', price: '', description: '',
    restricted: false, consent_required: false, component_ids: ['', ''],
};

/** A6.3 — test panels/profiles: ordering a panel expands its component
 *  tests onto the requisition. A set price bills the bundle flat
 *  (A9.21); blank bills each component at its own list price. */
export default function LabPanels({ rows, sectionOptions, componentOptions }) {
    const { can } = usePermissions();
    const canCreate = can('A6.3.create');
    const canEdit = can('A6.3.edit');
    const canVoid = can('A6.3.void');
    const [dialog, setDialog] = useState(false);
    const [editing, setEditing] = useState(null);

    const form = useForm({ ...EMPTY });

    const openAdd = () => { setEditing(null); form.setData({ ...EMPTY }); form.clearErrors(); setDialog(true); };
    const openEdit = (r) => {
        setEditing(r);
        form.setData({
            name: r.name, lab_section_id: r.lab_section_id ?? '',
            price: r.price !== null ? String(r.price) : '',
            description: r.description ?? '',
            restricted: r.restricted, consent_required: r.consent_required,
            component_ids: r.components.map((c) => c.id),
        });
        form.clearErrors();
        setDialog(true);
    };

    const setComponent = (idx, v) => form.setData('component_ids',
        form.data.component_ids.map((c, i) => (i === idx ? v : c)));
    const addComponent = () => form.setData('component_ids', [...form.data.component_ids, '']);
    const dropComponent = (idx) => form.setData('component_ids',
        form.data.component_ids.filter((_, i) => i !== idx));

    const submit = () => {
        const payload = { ...form.data, component_ids: form.data.component_ids.filter((c) => c !== '') };
        if (editing) {
            form.transform(() => payload)
                .put(url(`masters/lab-panels/${editing.id}`), { preserveScroll: true, onSuccess: () => setDialog(false) });
        } else {
            form.transform(() => payload)
                .post(url('masters/lab-panels'), { preserveScroll: true, onSuccess: () => setDialog(false) });
        }
    };
    const toggle = (r) => form.transform(() => ({}))
        .patch(url(`masters/lab-panels/${r.id}/status`), { preserveScroll: true });
    const destroy = (r) => form.transform(() => ({}))
        .delete(url(`masters/lab-panels/${r.id}`), { preserveScroll: true });

    const picked = form.data.component_ids.filter((c) => c !== '');
    const ready = form.data.name.trim() && picked.length >= 2
        && new Set(picked).size === picked.length;
    const componentError = Object.keys(form.errors).find((k) => k.startsWith('component_ids'));

    const columns = [
        { accessorKey: 'code', header: 'Code', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}</span> },
        { accessorKey: 'name', header: 'Panel', cell: ({ getValue }) => <span className="font-medium">{getValue()}</span> },
        { accessorKey: 'section', header: 'Section' },
        {
            accessorKey: 'components', header: 'Components',
            cell: ({ row }) => (
                <div className="flex flex-wrap gap-1">
                    {row.original.components.map((c) => (
                        <Badge key={c.id} variant="outline">{c.name}</Badge>
                    ))}
                </div>
            ),
        },
        {
            accessorKey: 'price', header: 'Bundle price',
            cell: ({ getValue }) => getValue() !== null
                ? <span className="tabular-nums">{formatCurrency(getValue())}</span>
                : <Badge variant="secondary">sum of components</Badge>,
        },
        { accessorKey: 'expanded_orders', header: 'Orders', cell: ({ getValue }) => <span className="tabular-nums">{getValue()}</span> },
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
                    {canVoid && <ActionButton size="sm" variant="ghost" onClick={() => destroy(row.original)}><Trash2 className="h-4 w-4 text-red-600" /></ActionButton>}
                </div>
            ),
        }] : []),
    ];

    return (
        <AppLayout
            title="Test Panels / Profiles"
            description="A6.3 — a panel orders a set of component tests; a set price bills the bundle flat, blank bills each component."
            breadcrumbs={[{ label: 'Masters' }, { label: 'Lab panels' }]}
        >
            <Section title="Panels" description="The picker expands the components onto the requisition — the panel itself is never collected."
                actions={canCreate && <Button size="sm" onClick={openAdd}><Plus className="h-4 w-4" /> Add panel</Button>}>
                <DataTable columns={columns} data={rows} pageSize={15}
                    searchPlaceholder="Search panels…"
                    emptyTitle="No panels" emptyDescription="Bundle common order sets (Lipid Profile, Antenatal Profile…) so ordering writes every component line at once." />
            </Section>

            <Dialog open={dialog} onOpenChange={setDialog}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{editing ? 'Edit' : 'Add'} panel</DialogTitle>
                        <DialogDescription>e.g. “Lipid Profile” → Total cholesterol + LDL + HDL + Triglycerides.</DialogDescription>
                    </DialogHeader>
                    <div className="grid grid-cols-2 gap-3">
                        <FormField label="Panel name" required error={form.errors.name}>
                            <Input value={form.data.name} maxLength={100}
                                onChange={(e) => form.setData('name', e.target.value)} />
                        </FormField>
                        <FormField label="Lab section" error={form.errors.lab_section_id}>
                            <SearchableSelect value={form.data.lab_section_id}
                                onChange={(v) => form.setData('lab_section_id', v)}
                                options={sectionOptions} placeholder="— section —" />
                        </FormField>
                    </div>
                    <div className="grid grid-cols-2 gap-3">
                        <FormField label="Bundle price" error={form.errors.price}
                            hint="Blank = each component bills at its own price">
                            <Input type="number" min="0" step="0.01" value={form.data.price}
                                onChange={(e) => form.setData('price', e.target.value)} />
                        </FormField>
                        <div className="flex items-end gap-4 pb-1">
                            <label className="flex items-center gap-2 text-sm">
                                <input type="checkbox" className="rounded" checked={form.data.restricted}
                                    onChange={(e) => form.setData('restricted', e.target.checked)} />
                                Restricted (S-8)
                            </label>
                            <label className="flex items-center gap-2 text-sm">
                                <input type="checkbox" className="rounded" checked={form.data.consent_required}
                                    onChange={(e) => form.setData('consent_required', e.target.checked)} />
                                Consent (C-11)
                            </label>
                        </div>
                    </div>
                    <FormField label="Component tests" required error={form.errors[componentError]}
                        hint="Every component lands as its own order line — pick at least two">
                        <div className="space-y-2">
                            {form.data.component_ids.map((cid, idx) => (
                                <div key={idx} className="flex items-center gap-2">
                                    <div className="flex-1">
                                        <SearchableSelect value={cid}
                                            onChange={(v) => setComponent(idx, v)}
                                            options={componentOptions} placeholder="— test —" />
                                    </div>
                                    <ActionButton type="button" size="sm" variant="ghost" onClick={() => dropComponent(idx)}
                                        disabled={form.data.component_ids.length <= 2}>
                                        <X className="h-4 w-4" />
                                    </ActionButton>
                                </div>
                            ))}
                            <Button type="button" size="sm" variant="outline" onClick={addComponent}>
                                <Plus className="h-4 w-4" /> Add component
                            </Button>
                        </div>
                    </FormField>
                    <FormField label="Description" error={form.errors.description}>
                        <Input value={form.data.description} maxLength={500}
                            onChange={(e) => form.setData('description', e.target.value)} />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setDialog(false)}>Cancel</Button>
                        <Button onClick={submit} disabled={!ready}>{editing ? 'Save' : 'Add'}</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
