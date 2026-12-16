import { useState } from 'react';
import { router, useForm, usePage } from '@inertiajs/react';
import { Pencil, Shield, Star, Trash2, UserPlus, Users } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { DataTable } from '@/src/components/data-display/data-table';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/src/components/ui/dialogs';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/src/components/ui/tooltips';
import { FormField } from '@/src/components/ui/forms';
import { Input } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const selectClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-sm transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring';

function ActionButton({ label, onClick, href, destructive, children }) {
    const cls = cn(
        'inline-flex h-8 w-8 items-center justify-center rounded-md border border-input bg-white text-muted-foreground shadow-sm transition-colors hover:bg-gray-50 hover:text-foreground',
        destructive && 'text-destructive hover:bg-destructive/10'
    );
    return (
        <Tooltip delayDuration={0}>
            <TooltipTrigger asChild>
                {href
                    ? <a href={href} className={cls} aria-label={label}>{children}</a>
                    : <button type="button" onClick={onClick} className={cls} aria-label={label}>{children}</button>}
            </TooltipTrigger>
            <TooltipContent>{label}</TooltipContent>
        </Tooltip>
    );
}

const emptyContact = {
    name: '', relationship_type_id: '', phone: '', alt_phone: '',
    email: '', address: '', is_primary: false, is_guardian: false, is_guarantor: false,
};

function Flag({ label, checked, onChange }) {
    return (
        <label className="flex cursor-pointer items-center gap-2 text-sm">
            <input type="checkbox" checked={checked} onChange={(e) => onChange(e.target.checked)}
                className="h-4 w-4 rounded border-input text-[#0d4f43] focus:ring-[#0d4f43]" />
            {label}
        </label>
    );
}

/** B1.5 — next-of-kin / guardian / guarantor contacts. The primary
 *  contact writes back to the patient's inline NOK fields. */
export default function Contacts({ patient, contacts, relationshipTypes }) {
    const { flash } = usePage().props;
    const { can } = usePermissions();
    const [editing, setEditing] = useState(null); // contact being edited
    const [deleting, setDeleting] = useState(null);

    const form = useForm({ ...emptyContact });
    const canEdit = can('B1.5.edit');

    const startEdit = (c) => {
        setEditing(c);
        form.setData({
            name: c.name ?? '',
            relationship_type_id: c.relationship_type_id ?? '',
            phone: c.phone ?? '',
            alt_phone: c.alt_phone ?? '',
            email: c.email ?? '',
            address: c.address ?? '',
            is_primary: c.is_primary,
            is_guardian: c.is_guardian,
            is_guarantor: c.is_guarantor,
        });
    };

    const cancelEdit = () => { setEditing(null); form.reset(); };

    const submit = (e) => {
        e.preventDefault();
        if (editing) {
            form.put(url(`patients/${patient.id}/contacts/${editing.id}`), {
                preserveScroll: true,
                onSuccess: cancelEdit,
            });
        } else {
            form.post(url(`patients/${patient.id}/contacts`), {
                preserveScroll: true,
                onSuccess: () => form.reset(),
            });
        }
    };

    const setPrimary = (c) =>
        router.patch(url(`patients/${patient.id}/contacts/${c.id}/primary`), {}, { preserveScroll: true });

    const destroy = () =>
        router.delete(url(`patients/${patient.id}/contacts/${deleting.id}`), {
            preserveScroll: true,
            onFinish: () => setDeleting(null),
        });

    const columns = [
        {
            accessorKey: 'name',
            header: 'Name',
            cell: ({ row }) => (
                <div>
                    <div className="font-medium">{row.original.name}</div>
                    <div className="text-xs text-muted-foreground">{row.original.relationship ?? '—'}</div>
                </div>
            ),
        },
        {
            accessorKey: 'phone',
            header: 'Phone',
            cell: ({ row }) => (
                <div>
                    <div className="text-sm">{row.original.phone}</div>
                    {row.original.alt_phone && (
                        <div className="text-xs text-muted-foreground">{row.original.alt_phone}</div>
                    )}
                </div>
            ),
        },
        {
            accessorKey: 'flags',
            header: 'Roles',
            enableSorting: false,
            cell: ({ row }) => (
                <div className="flex flex-wrap gap-1">
                    {row.original.flags.length
                        ? row.original.flags.map((f) => (
                            <Badge key={f} variant={f === 'Primary NOK' ? 'default' : 'secondary'}>{f}</Badge>
                        ))
                        : <span className="text-muted-foreground">—</span>}
                </div>
            ),
        },
        { accessorKey: 'email', header: 'Email', cell: ({ getValue }) => getValue() ?? <span className="text-muted-foreground">—</span> },
        {
            accessorKey: 'created_at',
            header: 'Added',
            cell: ({ getValue }) => <span className="text-sm">{formatDateTime(getValue())}</span>,
        },
        {
            id: 'actions',
            header: 'Actions',
            enableSorting: false,
            cell: ({ row }) => (
                <div className="flex items-center gap-1">
                    {canEdit && !row.original.is_primary && (
                        <ActionButton label="Make primary NOK" onClick={() => setPrimary(row.original)}>
                            <Star className="h-4 w-4" />
                        </ActionButton>
                    )}
                    {canEdit && (
                        <ActionButton label="Edit" onClick={() => startEdit(row.original)}>
                            <Pencil className="h-4 w-4" />
                        </ActionButton>
                    )}
                    {can('B1.5.void') && (
                        <ActionButton label="Remove" destructive onClick={() => setDeleting(row.original)}>
                            <Trash2 className="h-4 w-4" />
                        </ActionButton>
                    )}
                </div>
            ),
        },
    ];

    return (
        <AppLayout
            title={`Contacts — ${patient.name}`}
            description={`${patient.mrn} · Next of kin, guardians who may consent, and guarantors accepting financial liability.`}
            breadcrumbs={[
                { label: 'Patients', href: url('patients') },
                { label: patient.mrn, href: url(`patients/${patient.id}`) },
                { label: 'Contacts' },
            ]}
        >
            {flash?.success && (
                <div className="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                    {flash.success}
                </div>
            )}

            <div className="grid max-w-6xl grid-cols-1 gap-6 lg:grid-cols-3">
                {/* Primary NOK + form */}
                <section className="space-y-6">
                    <div className="rounded-lg border bg-white p-6 shadow-sm">
                        <h2 className="mb-3 flex items-center gap-2 text-sm font-semibold">
                            <Shield className="h-4 w-4 text-[#0d4f43]" /> Primary next of kin
                        </h2>
                        {patient.nok ? (
                            <div className="space-y-1 text-sm">
                                <div className="font-medium">{patient.nok.name}</div>
                                <div className="text-muted-foreground">
                                    {patient.nok.relationship ?? '—'} · {patient.nok.phone ?? 'no phone'}
                                </div>
                                <p className="pt-2 text-xs text-muted-foreground">
                                    Stored on the patient record — set at registration or by
                                    promoting a contact below.
                                </p>
                            </div>
                        ) : (
                            <p className="text-sm text-muted-foreground">
                                No next of kin recorded. Add a contact and mark it primary.
                            </p>
                        )}
                    </div>

                    {(editing ? canEdit : can('B1.5.create')) && (
                        <form onSubmit={submit} className="space-y-4 rounded-lg border bg-white p-6 shadow-sm">
                            <h2 className="flex items-center gap-2 text-sm font-semibold">
                                <UserPlus className="h-4 w-4 text-[#0d4f43]" />
                                {editing ? `Edit “${editing.name}”` : 'Add a contact'}
                            </h2>
                            <FormField label="Full name" required error={form.errors.name}>
                                <Input value={form.data.name}
                                    onChange={(e) => form.setData('name', e.target.value)} />
                            </FormField>
                            <div className="grid grid-cols-2 gap-4">
                                <FormField label="Relationship" error={form.errors.relationship_type_id}>
                                    <select className={selectClass} value={form.data.relationship_type_id}
                                        onChange={(e) => form.setData('relationship_type_id', e.target.value)}>
                                        <option value="">—</option>
                                        {relationshipTypes.map((t) => (
                                            <option key={t.id} value={t.id}>{t.name}</option>
                                        ))}
                                    </select>
                                </FormField>
                                <FormField label="Phone" required error={form.errors.phone}>
                                    <Input value={form.data.phone}
                                        onChange={(e) => form.setData('phone', e.target.value)} />
                                </FormField>
                            </div>
                            <div className="grid grid-cols-2 gap-4">
                                <FormField label="Alt. phone" error={form.errors.alt_phone}>
                                    <Input value={form.data.alt_phone}
                                        onChange={(e) => form.setData('alt_phone', e.target.value)} />
                                </FormField>
                                <FormField label="Email" error={form.errors.email}>
                                    <Input type="email" value={form.data.email}
                                        onChange={(e) => form.setData('email', e.target.value)} />
                                </FormField>
                            </div>
                            <FormField label="Address" error={form.errors.address}>
                                <Input value={form.data.address}
                                    onChange={(e) => form.setData('address', e.target.value)} />
                            </FormField>
                            <div className="flex flex-wrap gap-x-5 gap-y-2 border-t pt-4">
                                <Flag label="Primary NOK" checked={form.data.is_primary}
                                    onChange={(v) => form.setData('is_primary', v)} />
                                <Flag label="Guardian (may consent)" checked={form.data.is_guardian}
                                    onChange={(v) => form.setData('is_guardian', v)} />
                                <Flag label="Guarantor (pays bills)" checked={form.data.is_guarantor}
                                    onChange={(v) => form.setData('is_guarantor', v)} />
                            </div>
                            <div className="flex gap-2">
                                <Button type="submit" size="sm" disabled={form.processing}>
                                    {form.processing ? 'Saving…' : editing ? 'Save changes' : 'Add contact'}
                                </Button>
                                {editing && (
                                    <Button type="button" variant="outline" size="sm" onClick={cancelEdit}>
                                        Cancel
                                    </Button>
                                )}
                            </div>
                        </form>
                    )}
                </section>

                {/* Contacts table */}
                <section className="rounded-lg border bg-white p-6 shadow-sm lg:col-span-2">
                    <h2 className="mb-4 flex items-center gap-2 text-sm font-semibold">
                        <Users className="h-4 w-4 text-[#0d4f43]" /> All contacts
                    </h2>
                    <DataTable columns={columns} data={contacts}
                        searchPlaceholder="Search contacts…"
                        emptyTitle="No contacts" emptyDescription="Add a next of kin, guardian or guarantor." />
                </section>
            </div>

            <Dialog open={Boolean(deleting)} onOpenChange={(open) => !open && setDeleting(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Remove “{deleting?.name}”?</DialogTitle>
                        <DialogDescription>
                            The contact is soft-deleted and leaves the list. If it was the primary
                            next of kin, the patient's NOK fields keep the last values.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDeleting(null)}>Cancel</Button>
                        <Button variant="destructive" onClick={destroy}>Remove contact</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
