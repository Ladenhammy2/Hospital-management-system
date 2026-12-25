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
import { Checkbox, Input } from '@/src/components/ui/inputs';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { usePermissions } from '@/src/hooks/use-permissions';
import { url } from '@/src/lib/url';

const emptyRow = {
    name: '', price: '', description: '', facility_ids: [], active: true,
    items: [{ service_item_id: '', quantity: '1' }],
};

/** A9.21 — packages: service bundles charged as ONE invoice line at
 *  charge time. A flat price bills the bundle as-is; blank price bills
 *  the sum of components' resolved tariffs. The bill also lists each
 *  component at zero so the delivered contents stay visible. */
export default function Packages({ rows, serviceOptions, facilityOptions }) {
    const { can } = usePermissions();
    const canCreate = can('A9.21.create');
    const canEdit = can('A9.21.edit');
    const canVoid = can('A9.21.void');
    const [dialog, setDialog] = useState(false);
    const [editing, setEditing] = useState(null);

    const form = useForm({ ...emptyRow });

    const openAdd = () => { setEditing(null); form.setData({ ...emptyRow }); form.clearErrors(); setDialog(true); };
    const openEdit = (r) => {
        setEditing(r);
        form.setData({
            name: r.name,
            price: r.price ?? '',
            description: r.description ?? '',
            facility_ids: r.facility_ids ?? [],
            active: r.active,
            items: r.items.length
                ? r.items.map((i) => ({ service_item_id: i.service_item_id, quantity: String(i.quantity) }))
                : [{ service_item_id: '', quantity: '1' }],
        });
        form.clearErrors();
        setDialog(true);
    };

    const setItem = (idx, key, value) => form.setData('items',
        form.data.items.map((it, i) => (i === idx ? { ...it, [key]: value } : it)));
    const addItem = () => form.setData('items', [...form.data.items, { service_item_id: '', quantity: '1' }]);
    const dropItem = (idx) => form.setData('items', form.data.items.filter((_, i) => i !== idx));

    const submit = () => {
        const data = {
            ...form.data,
            price: form.data.price === '' ? null : parseFloat(form.data.price),
            items: form.data.items
                .filter((i) => i.service_item_id)
                .map((i) => ({ service_item_id: i.service_item_id, quantity: parseFloat(i.quantity) })),
        };
        if (editing) {
            form.transform(() => data).put(url(`masters/packages/${editing.id}`), {
                preserveScroll: true, onSuccess: () => setDialog(false),
            });
        } else {
            form.transform(() => data).post(url('masters/packages'), {
                preserveScroll: true, onSuccess: () => setDialog(false),
            });
        }
    };

    const toggle = (r) => form.transform(() => ({}))
        .patch(url(`masters/packages/${r.id}/status`), { preserveScroll: true });
    const destroy = (r) => form.transform(() => ({}))
        .delete(url(`masters/packages/${r.id}`), { preserveScroll: true });

    const itemError = Object.keys(form.errors).find((k) => k.startsWith('items'));
    const valid = form.data.name.trim()
        && form.data.items.some((i) => i.service_item_id)
        && form.data.items.filter((i) => i.service_item_id).every((i) => parseFloat(i.quantity) > 0);

    const columns = [
        { accessorKey: 'code', header: 'Code', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}</span> },
        { accessorKey: 'name', header: 'Package' },
        {
            accessorKey: 'items', header: 'Contents',
            cell: ({ row }) => (
                <div className="flex flex-wrap gap-1">
                    {row.original.items.map((i) => (
                        <Badge key={i.service_item_id} variant="outline">{i.name} ×{i.quantity}</Badge>
                    ))}
                </div>
            ),
        },
        {
            accessorKey: 'price', header: 'Bundle price',
            cell: ({ getValue }) => getValue() === null
                ? <span className="text-xs text-muted-foreground">sum of tariffs</span>
                : <MoneyDisplay amount={getValue()} />,
        },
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
            title="Packages"
            description="A9.21 — service bundles charged as one invoice line. A flat bundle price wins; blank price bills the sum of component tariffs. Components post as zero-price detail rows."
            breadcrumbs={[{ label: 'Masters' }, { label: 'Packages' }]}
        >
            <Section title="Packages" description="Bundles bill through B9.1 — pick a package on a charge line and it expands."
                actions={canCreate && <Button size="sm" onClick={openAdd}><Plus className="h-4 w-4" /> Add package</Button>}>
                <DataTable columns={columns} data={rows} pageSize={15}
                    searchPlaceholder="Search packages…"
                    empty={{ title: 'No packages', description: 'Bundle services so a bill can charge the whole set in one line.' }} />
            </Section>

            <Dialog open={dialog} onOpenChange={setDialog}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{editing ? 'Edit' : 'Add'} package</DialogTitle>
                        <DialogDescription>The code auto-allocates on save (D-10).</DialogDescription>
                    </DialogHeader>
                    <div className="grid grid-cols-2 gap-3">
                        <FormField label="Package name" required error={form.errors.name}>
                            <Input value={form.data.name} maxLength={100}
                                onChange={(e) => form.setData('name', e.target.value)} />
                        </FormField>
                        <FormField label="Bundle price" error={form.errors.price}
                            hint="Empty = sum of component tariffs">
                            <Input type="number" step="any" min="0" value={form.data.price}
                                onChange={(e) => form.setData('price', e.target.value)} />
                        </FormField>
                    </div>
                    <FormField label="Components" required error={itemError ? form.errors[itemError] : null}>
                        <div className="space-y-2">
                            {form.data.items.map((item, idx) => (
                                <div key={idx} className="flex items-center gap-2">
                                    <div className="flex-1">
                                        <SearchableSelect value={item.service_item_id}
                                            onChange={(v) => setItem(idx, 'service_item_id', v)}
                                            options={serviceOptions} placeholder="— service —" />
                                    </div>
                                    <Input type="number" step="any" min="0" className="w-24"
                                        value={item.quantity}
                                        onChange={(e) => setItem(idx, 'quantity', e.target.value)} />
                                    <ActionButton size="sm" variant="ghost" onClick={() => dropItem(idx)}
                                        disabled={form.data.items.length <= 1}>
                                        <X className="h-4 w-4" />
                                    </ActionButton>
                                </div>
                            ))}
                            <Button type="button" size="sm" variant="outline" onClick={addItem}>
                                <Plus className="h-4 w-4" /> Component
                            </Button>
                        </div>
                    </FormField>
                    <FormField label="Facilities (leave empty = all)" error={form.errors.facility_ids}>
                        <div className="flex flex-wrap gap-3 rounded-md border p-3">
                            {facilityOptions.map((b) => (
                                <label key={b.id} className="flex items-center gap-1.5 text-sm">
                                    <Checkbox checked={form.data.facility_ids.includes(b.id)}
                                        onChange={() => form.setData('facility_ids',
                                            form.data.facility_ids.includes(b.id)
                                                ? form.data.facility_ids.filter((x) => x !== b.id)
                                                : [...form.data.facility_ids, b.id])} />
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
                        <Button onClick={submit} disabled={!valid}>
                            {editing ? 'Save' : 'Add'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
