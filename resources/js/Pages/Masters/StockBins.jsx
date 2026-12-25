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
import { Input } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { url } from '@/src/lib/url';

const EMPTY = { store_id: '', code: '', name: '', description: '' };

/** A8.21 — stock bins: named shelf/put-away locations under a store;
 *  receipts can point a batch at a bin. A bin holding batches only
 *  deactivates. */
export default function StockBins({ rows, storeOptions }) {
    const { can } = usePermissions();
    const canCreate = can('A8.21.create');
    const canEdit = can('A8.21.edit');
    const canVoid = can('A8.21.void');
    const [dialog, setDialog] = useState(false);
    const [editing, setEditing] = useState(null);

    const form = useForm({ ...EMPTY });

    const openAdd = () => { setEditing(null); form.setData({ ...EMPTY }); form.clearErrors(); setDialog(true); };
    const openEdit = (r) => {
        setEditing(r);
        form.setData({ store_id: r.store_id, code: r.code, name: r.name, description: r.description ?? '' });
        form.clearErrors();
        setDialog(true);
    };

    const submit = () => {
        if (editing) {
            form.put(url(`masters/stock-bins/${editing.id}`), { preserveScroll: true, onSuccess: () => setDialog(false) });
        } else {
            form.post(url('masters/stock-bins'), { preserveScroll: true, onSuccess: () => setDialog(false) });
        }
    };
    const toggle = (r) => form.transform(() => ({}))
        .patch(url(`masters/stock-bins/${r.id}/status`), { preserveScroll: true });
    const destroy = (r) => form.transform(() => ({}))
        .delete(url(`masters/stock-bins/${r.id}`), { preserveScroll: true });

    const columns = [
        { accessorKey: 'store', header: 'Store' },
        { accessorKey: 'code', header: 'Code', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}</span> },
        { accessorKey: 'name', header: 'Name', cell: ({ getValue }) => <span className="font-medium">{getValue()}</span> },
        { accessorKey: 'batches', header: 'Batches', cell: ({ getValue }) => <span className="tabular-nums">{getValue()}</span> },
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
            title="Stock Bins"
            description="A8.21 — named shelf/put-away locations inside a store; receipts can place a batch in a bin."
            breadcrumbs={[{ label: 'Masters' }, { label: 'Stock bins' }]}
        >
            <Section title="Bins" description="Scoped per store — pick the store first, then name the shelf."
                actions={canCreate && <Button size="sm" onClick={openAdd}><Plus className="h-4 w-4" /> Add bin</Button>}>
                <DataTable columns={columns} data={rows} pageSize={15}
                    searchPlaceholder="Search bins…"
                    empty={{ title: 'No bins', description: 'Define shelf locations (A1, cold-room-2…) for put-away on receipt.' }} />
            </Section>

            <Dialog open={dialog} onOpenChange={setDialog}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{editing ? 'Edit' : 'Add'} bin</DialogTitle>
                        <DialogDescription>e.g. store “Main Pharmacy”, code A1, name “Shelf A row 1”.</DialogDescription>
                    </DialogHeader>
                    <FormField label="Store" required error={form.errors.store_id}>
                        <SearchableSelect value={form.data.store_id}
                            onChange={(v) => form.setData('store_id', v)}
                            options={storeOptions} placeholder="— store —" />
                    </FormField>
                    <div className="grid grid-cols-2 gap-3">
                        <FormField label="Code" required error={form.errors.code}>
                            <Input value={form.data.code} maxLength={30}
                                onChange={(e) => form.setData('code', e.target.value.toUpperCase())} />
                        </FormField>
                        <FormField label="Name" required error={form.errors.name}>
                            <Input value={form.data.name} maxLength={100}
                                onChange={(e) => form.setData('name', e.target.value)} />
                        </FormField>
                    </div>
                    <FormField label="Description" error={form.errors.description}>
                        <Input value={form.data.description} maxLength={300}
                            onChange={(e) => form.setData('description', e.target.value)} />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setDialog(false)}>Cancel</Button>
                        <Button onClick={submit}
                            disabled={!form.data.store_id || !form.data.code.trim() || !form.data.name.trim()}>
                            {editing ? 'Save' : 'Add'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
