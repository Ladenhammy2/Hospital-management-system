import { useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import { Ban, Download, Pencil, Plus, RotateCcw, Star, Trash2 } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { DataTable } from '@/src/components/data-display/data-table';
import { Badge } from '@/src/components/ui/badges';
import { ActionButton, Button } from '@/src/components/ui/buttons';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/src/components/ui/dialogs';
import { FormField } from '@/src/components/ui/forms';
import { Checkbox, Input, Textarea } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { url } from '@/src/lib/url';

/** A1.12 — Branches / Facilities / Sites. Exactly one main per
 *  company; a used branch deactivates instead of deleting (D-7). */
export default function Branches({ rows, trashed }) {
    const { can } = usePermissions();
    const canEdit = can('A1.12.edit');
    const canVoid = can('A1.12.void');

    const [dialog, setDialog] = useState(null);
    const [deleting, setDeleting] = useState(null);

    const empty = { name: '', code: '', email: '', phone: '', address: '', is_main: false, is_active: true };
    const form = useForm({ ...empty });

    const openCreate = () => { form.setData({ ...empty }); form.clearErrors(); setDialog({ mode: 'create' }); };
    const openEdit = (row) => {
        form.setData({
            name: row.name, code: row.code, email: row.email ?? '', phone: row.phone ?? '',
            address: row.address ?? '', is_main: row.is_main, is_active: row.is_active,
        });
        form.clearErrors();
        setDialog({ mode: 'edit', row });
    };

    const submit = () => {
        const opts = { preserveScroll: true, onSuccess: () => setDialog(null) };
        dialog.mode === 'create'
            ? form.post(url('branches'), opts)
            : form.put(url(`branches/${dialog.row.id}`), opts);
    };

    const toggleStatus = (row) => router.patch(url(`branches/${row.id}/status`), {}, { preserveScroll: true });
    const restore = (row) => router.patch(url(`branches/${row.id}/restore`), {}, { preserveScroll: true });
    const destroy = () => router.delete(url(`branches/${deleting.id}`), { onFinish: () => setDeleting(null) });

    const columns = [
        {
            accessorKey: 'name', header: 'Branch',
            cell: ({ row }) => (
                <div className="flex items-center gap-2">
                    <span className="font-medium">{row.original.name}</span>
                    {row.original.is_main && (
                        <Badge variant="secondary" className="gap-1">
                            <Star className="h-3 w-3 fill-current" /> Main
                        </Badge>
                    )}
                </div>
            ),
        },
        { accessorKey: 'code', header: 'Code', cell: ({ getValue }) => <span className="font-mono">{getValue()}</span> },
        { accessorKey: 'email', header: 'Email', cell: ({ getValue }) => getValue() ?? '—' },
        { accessorKey: 'phone', header: 'Phone', cell: ({ getValue }) => getValue() ?? '—' },
        {
            accessorKey: 'users_count', header: 'Users',
            cell: ({ row }) => `${row.original.active_users_count} active · ${row.original.assigned_users_count} assigned`,
        },
        {
            accessorKey: 'is_active', header: 'Status',
            cell: ({ getValue }) => getValue()
                ? <Badge variant="success">Active</Badge>
                : <Badge variant="secondary">Inactive</Badge>,
        },
        ...(canEdit || canVoid ? [{
            id: 'actions', header: '',
            cell: ({ row }) => (
                <div className="flex items-center justify-end gap-1">
                    {canEdit && (
                        <>
                            <ActionButton label="Edit" onClick={() => openEdit(row.original)}>
                                <Pencil />
                            </ActionButton>
                            {row.original.is_active ? (
                                <ActionButton label="Deactivate" destructive onClick={() => toggleStatus(row.original)}>
                                    <Ban />
                                </ActionButton>
                            ) : (
                                <ActionButton label="Activate" onClick={() => toggleStatus(row.original)}>
                                    <RotateCcw />
                                </ActionButton>
                            )}
                        </>
                    )}
                    {canVoid && (
                        <ActionButton label="Delete" destructive onClick={() => setDeleting(row.original)}>
                            <Trash2 />
                        </ActionButton>
                    )}
                </div>
            ),
        }] : []),
    ];

    const trashedColumns = [
        { accessorKey: 'name', header: 'Deleted branch' },
        { accessorKey: 'code', header: 'Code', cell: ({ getValue }) => <span className="font-mono">{getValue()}</span> },
        ...(canVoid ? [{
            id: 'actions', header: '',
            cell: ({ row }) => (
                <div className="flex items-center justify-end">
                    <ActionButton label="Restore" onClick={() => restore(row.original)}>
                        <RotateCcw />
                    </ActionButton>
                </div>
            ),
        }] : []),
    ];

    return (
        <AppLayout
            title="Branches / Facilities"
            description="Facilities under this company. Every record is branch-scoped — a used branch deactivates instead of deleting."
            breadcrumbs={[{ label: 'Administration' }, { label: 'Branches' }]}
            actions={
                <div className="flex items-center gap-2">
                    {can('A1.12.export') && (
                        <Button variant="outline" asChild>
                            <a href={url('branches-export')}>
                                <Download className="h-4 w-4" /> Export CSV
                            </a>
                        </Button>
                    )}
                    {can('A1.12.create') && (
                        <Button onClick={openCreate}>
                            <Plus className="h-4 w-4" /> New branch
                        </Button>
                    )}
                </div>
            }
        >
            <DataTable columns={columns} data={rows} searchPlaceholder="Search branches…" emptyTitle="No branches" />

            {trashed.length > 0 && (
                <div className="mt-8">
                    <h3 className="mb-2 text-sm font-medium text-muted-foreground">Deleted branches</h3>
                    <DataTable columns={trashedColumns} data={trashed} emptyTitle="None" />
                </div>
            )}

            <Dialog open={Boolean(dialog)} onOpenChange={(o) => !o && setDialog(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{dialog?.mode === 'create' ? 'New branch' : `Edit ${dialog?.row.name}`}</DialogTitle>
                        <DialogDescription>
                            The first branch is always the main one; setting main here clears it elsewhere.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid grid-cols-2 gap-3">
                        <FormField label="Name" required error={form.errors.name}>
                            <Input value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} />
                        </FormField>
                        <FormField label="Code" required error={form.errors.code} hint="Short uppercase code, e.g. WEST.">
                            <Input value={form.data.code} onChange={(e) => form.setData('code', e.target.value)} />
                        </FormField>
                        <FormField label="Email" error={form.errors.email}>
                            <Input type="email" value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} />
                        </FormField>
                        <FormField label="Phone" error={form.errors.phone}>
                            <Input value={form.data.phone} onChange={(e) => form.setData('phone', e.target.value)} />
                        </FormField>
                        <FormField label="Address" error={form.errors.address} className="col-span-2">
                            <Textarea value={form.data.address} onChange={(e) => form.setData('address', e.target.value)} />
                        </FormField>
                        <FormField label="Main branch" error={form.errors.is_main}>
                            <label className="flex h-9 items-center gap-2 text-sm">
                                <Checkbox checked={form.data.is_main} onChange={(e) => form.setData('is_main', e.target.checked)} />
                                Primary facility for this company
                            </label>
                        </FormField>
                        <FormField label="Status" error={form.errors.is_active}>
                            <label className="flex h-9 items-center gap-2 text-sm">
                                <Checkbox checked={form.data.is_active} onChange={(e) => form.setData('is_active', e.target.checked)} />
                                Active
                            </label>
                        </FormField>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDialog(null)}>Cancel</Button>
                        <Button onClick={submit} disabled={form.processing}>Save</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={Boolean(deleting)} onOpenChange={(o) => !o && setDeleting(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Delete {deleting?.name}?</DialogTitle>
                        <DialogDescription>
                            Refused while users, visits or facilities reference it — deactivate instead.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDeleting(null)}>Cancel</Button>
                        <Button variant="destructive" onClick={destroy}>Delete</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
