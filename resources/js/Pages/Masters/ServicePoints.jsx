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

const EMPTY = { branch_id: '', point: '', code: '', name: '', description: '' };

/** A10.3 — service points: the physical desks/counters a queue lane
 *  is called from. A desk that has announced tokens only deactivates. */
export default function ServicePoints({ rows, branchOptions, pointOptions }) {
    const { can } = usePermissions();
    const canCreate = can('A10.3.create');
    const canEdit = can('A10.3.edit');
    const canVoid = can('A10.3.void');
    const [dialog, setDialog] = useState(false);
    const [editing, setEditing] = useState(null);

    const form = useForm({ ...EMPTY });

    const openAdd = () => { setEditing(null); form.setData({ ...EMPTY }); form.clearErrors(); setDialog(true); };
    const openEdit = (r) => {
        setEditing(r);
        form.setData({
            branch_id: r.branch_id, point: r.point, code: r.code,
            name: r.name, description: r.description ?? '',
        });
        form.clearErrors();
        setDialog(true);
    };

    const submit = () => {
        if (editing) {
            form.put(url(`masters/service-points/${editing.id}`), { preserveScroll: true, onSuccess: () => setDialog(false) });
        } else {
            form.post(url('masters/service-points'), { preserveScroll: true, onSuccess: () => setDialog(false) });
        }
    };
    const toggle = (r) => form.transform(() => ({}))
        .patch(url(`masters/service-points/${r.id}/status`), { preserveScroll: true });
    const destroy = (r) => form.transform(() => ({}))
        .delete(url(`masters/service-points/${r.id}`), { preserveScroll: true });

    const columns = [
        { accessorKey: 'branch', header: 'Facility' },
        { accessorKey: 'point_label', header: 'Queue lane', cell: ({ getValue }) => <Badge variant="outline">{getValue()}</Badge> },
        { accessorKey: 'code', header: 'Code', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}</span> },
        { accessorKey: 'name', header: 'Desk', cell: ({ getValue }) => <span className="font-medium">{getValue()}</span> },
        { accessorKey: 'calls', header: 'Calls made', cell: ({ getValue }) => <span className="tabular-nums">{getValue()}</span> },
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
            title="Service Points / Counters"
            description="A10.3 — the physical desks a queue lane is called from; calls stamp the desk onto the token."
            breadcrumbs={[{ label: 'Masters' }, { label: 'Service points' }]}
        >
            <Section title="Desks" description="Scoped per facility — pick the branch, the lane it serves, then name the desk."
                actions={canCreate && <Button size="sm" onClick={openAdd}><Plus className="h-4 w-4" /> Add desk</Button>}>
                <DataTable columns={columns} data={rows} pageSize={15}
                    searchPlaceholder="Search desks…"
                    empty={{ title: 'No desks', description: 'Define the counters/desk rooms the queue calls from (Reception desk 1, Triage room 2…).' }} />
            </Section>

            <Dialog open={dialog} onOpenChange={setDialog}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{editing ? 'Edit' : 'Add'} desk</DialogTitle>
                        <DialogDescription>e.g. facility “Main”, lane Triage, code TRG-1, name “Triage room 1”.</DialogDescription>
                    </DialogHeader>
                    <div className="grid grid-cols-2 gap-3">
                        <FormField label="Facility" required error={form.errors.branch_id}>
                            <SearchableSelect value={form.data.branch_id}
                                onChange={(v) => form.setData('branch_id', v)}
                                options={branchOptions} placeholder="— facility —" />
                        </FormField>
                        <FormField label="Queue lane" required error={form.errors.point}>
                            <SearchableSelect value={form.data.point}
                                onChange={(v) => form.setData('point', v)}
                                options={pointOptions} placeholder="— lane —" />
                        </FormField>
                    </div>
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
                            disabled={!form.data.branch_id || !form.data.point || !form.data.code.trim() || !form.data.name.trim()}>
                            {editing ? 'Save' : 'Add'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
