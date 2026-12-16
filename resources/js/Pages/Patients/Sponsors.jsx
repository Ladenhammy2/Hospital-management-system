import { useState } from 'react';
import { router, useForm, usePage } from '@inertiajs/react';
import { Building2, Pencil, ShieldCheck, Star, Trash2 } from 'lucide-react';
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
import { formatCurrency, formatDate, formatDateTime } from '@/src/lib/formatters';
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

const emptyLink = {
    sponsor_id: '', member_no: '', policy_no: '', valid_from: '',
    valid_to: '', coverage_limit: '', is_primary: false, notes: '',
};

/** B1.8 — patient ↔ sponsor coverage links. A "current" link satisfies
 *  sponsor-gated categories (B1.9) and feeds billing's payer pick. */
export default function Sponsors({ patient, links, sponsors }) {
    const { flash } = usePage().props;
    const { can } = usePermissions();
    const [editing, setEditing] = useState(null);
    const [deleting, setDeleting] = useState(null);

    const form = useForm({ ...emptyLink });
    const canEdit = can('B1.8.edit');

    const startEdit = (l) => {
        setEditing(l);
        form.setData({
            sponsor_id: l.sponsor_id ?? '',
            member_no: l.member_no ?? '',
            policy_no: l.policy_no ?? '',
            valid_from: l.valid_from ?? '',
            valid_to: l.valid_to ?? '',
            coverage_limit: l.coverage_limit ?? '',
            is_primary: l.is_primary,
            notes: l.notes ?? '',
        });
    };

    const cancelEdit = () => { setEditing(null); form.reset(); };

    const submit = (e) => {
        e.preventDefault();
        if (editing) {
            form.put(url(`patients/${patient.id}/sponsors/${editing.id}`), {
                preserveScroll: true, onSuccess: cancelEdit,
            });
        } else {
            form.post(url(`patients/${patient.id}/sponsors`), {
                preserveScroll: true, onSuccess: () => form.reset(),
            });
        }
    };

    const setPrimary = (l) =>
        router.patch(url(`patients/${patient.id}/sponsors/${l.id}/primary`), {}, { preserveScroll: true });

    const destroy = () =>
        router.delete(url(`patients/${patient.id}/sponsors/${deleting.id}`), {
            preserveScroll: true, onFinish: () => setDeleting(null),
        });

    const columns = [
        {
            accessorKey: 'sponsor_name',
            header: 'Sponsor',
            cell: ({ row }) => (
                <div>
                    <div className="flex items-center gap-1.5 font-medium">
                        {row.original.sponsor_name}
                        {row.original.is_primary && <Badge variant="default">Primary</Badge>}
                    </div>
                    <div className="text-xs capitalize text-muted-foreground">{row.original.sponsor_type}</div>
                </div>
            ),
        },
        {
            accessorKey: 'member_no',
            header: 'Member / policy',
            cell: ({ row }) => (
                <div className="text-sm">
                    {row.original.member_no ?? <span className="text-muted-foreground">—</span>}
                    {row.original.policy_no && (
                        <div className="text-xs text-muted-foreground">Policy {row.original.policy_no}</div>
                    )}
                </div>
            ),
        },
        {
            accessorKey: 'valid_from',
            header: 'Validity',
            cell: ({ row }) => (
                <div className="text-sm">
                    {row.original.valid_from ? formatDate(row.original.valid_from) : '—'}
                    {' → '}
                    {row.original.valid_to ? formatDate(row.original.valid_to) : 'open'}
                </div>
            ),
        },
        {
            accessorKey: 'is_current',
            header: 'Status',
            cell: ({ row }) => (
                <Badge variant={row.original.is_current ? 'success' : 'secondary'}>
                    {row.original.is_current ? 'in force' : 'not in force'}
                </Badge>
            ),
        },
        {
            accessorKey: 'coverage_limit',
            header: 'Limit',
            cell: ({ getValue }) => getValue() != null
                ? <span className="text-sm">{formatCurrency(getValue())}</span>
                : <span className="text-muted-foreground">—</span>,
        },
        {
            accessorKey: 'created_at',
            header: 'Linked',
            cell: ({ row }) => (
                <div>
                    <div className="text-sm">{formatDateTime(row.original.created_at)}</div>
                    <div className="text-xs text-muted-foreground">{row.original.created_by ?? '—'}</div>
                </div>
            ),
        },
        {
            id: 'actions',
            header: 'Actions',
            enableSorting: false,
            cell: ({ row }) => (
                <div className="flex items-center gap-1">
                    {canEdit && !row.original.is_primary && (
                        <ActionButton label="Make primary payer" onClick={() => setPrimary(row.original)}>
                            <Star className="h-4 w-4" />
                        </ActionButton>
                    )}
                    {canEdit && (
                        <ActionButton label="Edit" onClick={() => startEdit(row.original)}>
                            <Pencil className="h-4 w-4" />
                        </ActionButton>
                    )}
                    {can('B1.8.void') && (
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
            title={`Sponsors — ${patient.name}`}
            description={`${patient.mrn} · Insurance and sponsor coverage. A link in force satisfies sponsor-gated categories and tells billing who pays.`}
            breadcrumbs={[
                { label: 'Patients', href: url('patients') },
                { label: patient.mrn, href: url(`patients/${patient.id}`) },
                { label: 'Sponsors' },
            ]}
        >
            {flash?.success && (
                <div className="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                    {flash.success}
                </div>
            )}
            {form.errors.sponsor_id && (
                <div className="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                    {form.errors.sponsor_id}
                </div>
            )}

            <div className="grid max-w-6xl grid-cols-1 gap-6 lg:grid-cols-3">
                {(editing ? canEdit : can('B1.8.create')) && (
                    <section>
                        <form onSubmit={submit} className="space-y-4 rounded-lg border bg-white p-6 shadow-sm">
                            <h2 className="flex items-center gap-2 text-sm font-semibold">
                                <ShieldCheck className="h-4 w-4 text-[#0d4f43]" />
                                {editing ? 'Edit coverage' : 'Link a sponsor'}
                            </h2>
                            <FormField label="Sponsor" required error={form.errors.sponsor_id}>
                                <select className={selectClass} value={form.data.sponsor_id}
                                    onChange={(e) => form.setData('sponsor_id', e.target.value)}>
                                    <option value="">—</option>
                                    {sponsors.map((s) => (
                                        <option key={s.id} value={s.id}>{s.name} ({s.sponsor_type})</option>
                                    ))}
                                </select>
                            </FormField>
                            <div className="grid grid-cols-2 gap-4">
                                <FormField label="Member no." error={form.errors.member_no}>
                                    <Input value={form.data.member_no}
                                        onChange={(e) => form.setData('member_no', e.target.value)} />
                                </FormField>
                                <FormField label="Policy no." error={form.errors.policy_no}>
                                    <Input value={form.data.policy_no}
                                        onChange={(e) => form.setData('policy_no', e.target.value)} />
                                </FormField>
                            </div>
                            <div className="grid grid-cols-2 gap-4">
                                <FormField label="Valid from" error={form.errors.valid_from}>
                                    <Input type="date" value={form.data.valid_from}
                                        onChange={(e) => form.setData('valid_from', e.target.value)} />
                                </FormField>
                                <FormField label="Valid to" error={form.errors.valid_to}
                                    hint="Leave empty for open-ended">
                                    <Input type="date" value={form.data.valid_to}
                                        onChange={(e) => form.setData('valid_to', e.target.value)} />
                                </FormField>
                            </div>
                            <FormField label="Coverage limit" error={form.errors.coverage_limit}
                                hint="Leave empty for unlimited">
                                <Input type="number" min="0" step="0.01" value={form.data.coverage_limit}
                                    onChange={(e) => form.setData('coverage_limit', e.target.value)} />
                            </FormField>
                            <FormField label="Notes" error={form.errors.notes}>
                                <Input value={form.data.notes}
                                    onChange={(e) => form.setData('notes', e.target.value)} />
                            </FormField>
                            <label className="flex cursor-pointer items-center gap-2 text-sm">
                                <input type="checkbox" checked={form.data.is_primary}
                                    onChange={(e) => form.setData('is_primary', e.target.checked)}
                                    className="h-4 w-4 rounded border-input text-[#0d4f43] focus:ring-[#0d4f43]" />
                                Primary payer (bills here first)
                            </label>
                            <div className="flex gap-2">
                                <Button type="submit" size="sm" disabled={form.processing}>
                                    {form.processing ? 'Saving…' : editing ? 'Save changes' : 'Link sponsor'}
                                </Button>
                                {editing && (
                                    <Button type="button" variant="outline" size="sm" onClick={cancelEdit}>
                                        Cancel
                                    </Button>
                                )}
                            </div>
                        </form>
                    </section>
                )}

                <section className={cn('rounded-lg border bg-white p-6 shadow-sm',
                    (editing ? canEdit : can('B1.8.create')) ? 'lg:col-span-2' : 'lg:col-span-3')}>
                    <h2 className="mb-4 flex items-center gap-2 text-sm font-semibold">
                        <Building2 className="h-4 w-4 text-[#0d4f43]" /> Coverage
                    </h2>
                    <DataTable columns={columns} data={links}
                        searchPlaceholder="Search coverage…"
                        emptyTitle="No sponsors linked"
                        emptyDescription="Link an insurer, employer or scheme that pays for this patient." />
                </section>
            </div>

            <Dialog open={Boolean(deleting)} onOpenChange={(open) => !open && setDeleting(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Remove link to “{deleting?.sponsor_name}”?</DialogTitle>
                        <DialogDescription>
                            The coverage row is soft-deleted and retained for audit. If it was
                            satisfying a sponsor-gated category, future changes to that category
                            will be blocked until another link is in force.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDeleting(null)}>Cancel</Button>
                        <Button variant="destructive" onClick={destroy}>Remove link</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
