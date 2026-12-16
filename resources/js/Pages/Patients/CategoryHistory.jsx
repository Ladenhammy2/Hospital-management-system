import { useState } from 'react';
import { router, useForm, usePage } from '@inertiajs/react';
import { ArrowRight, Check, History, Tag, X } from 'lucide-react';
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
import { FormField } from '@/src/components/ui/forms';
import { Input } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const selectClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-sm transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring';

const STATUS_VARIANTS = { applied: 'default', pending: 'warning', rejected: 'destructive' };

/** B1.9 — category change history. Restricted categories either block
 *  (requires_sponsor) or queue for approval (requires_approval); every
 *  attempt is an append-only history row. */
export default function CategoryHistory({ patient, changes, categories }) {
    const { flash } = usePage().props;
    const { can } = usePermissions();
    const [rejecting, setRejecting] = useState(null);

    const form = useForm({ patient_category_id: '', reason: '' });
    const rejectForm = useForm({ rejection_reason: '' });

    const selected = categories.find((c) => String(c.id) === String(form.data.patient_category_id));

    const submit = (e) => {
        e.preventDefault();
        form.post(url(`patients/${patient.id}/category`), {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    const approve = (c) =>
        router.post(url(`patients/${patient.id}/category/${c.id}/approve`), {}, { preserveScroll: true });

    const reject = () =>
        rejectForm.post(url(`patients/${patient.id}/category/${rejecting.id}/reject`), {
            preserveScroll: true,
            onFinish: () => setRejecting(null),
        });

    const columns = [
        {
            accessorKey: 'created_at',
            header: 'When',
            cell: ({ getValue }) => <span className="text-sm">{formatDateTime(getValue())}</span>,
        },
        {
            id: 'change',
            header: 'Change',
            enableSorting: false,
            cell: ({ row }) => (
                <div className="flex items-center gap-2 text-sm">
                    <span>{row.original.from}</span>
                    <ArrowRight className="h-3.5 w-3.5 text-muted-foreground" />
                    <span className="font-medium">{row.original.to}</span>
                </div>
            ),
        },
        {
            accessorKey: 'status',
            header: 'Status',
            cell: ({ row }) => (
                <div>
                    <Badge variant={STATUS_VARIANTS[row.original.status] ?? 'secondary'}>
                        {row.original.status}
                    </Badge>
                    {row.original.status === 'rejected' && row.original.rejection_reason && (
                        <div className="mt-1 text-xs text-muted-foreground">{row.original.rejection_reason}</div>
                    )}
                </div>
            ),
        },
        {
            accessorKey: 'requested_by',
            header: 'Requested by',
            cell: ({ row }) => (
                <div>
                    <div className="text-sm">{row.original.requested_by ?? '—'}</div>
                    {row.original.approved_by && (
                        <div className="text-xs text-muted-foreground">
                            {row.original.status === 'rejected' ? 'Rejected' : 'Approved'} by {row.original.approved_by}
                        </div>
                    )}
                </div>
            ),
        },
        { accessorKey: 'reason', header: 'Reason', cell: ({ getValue }) => <span className="text-sm">{getValue()}</span> },
        {
            id: 'actions',
            header: 'Actions',
            enableSorting: false,
            cell: ({ row }) =>
                row.original.status === 'pending' && can('B1.9.approve') ? (
                    <div className="flex items-center gap-2">
                        <Button size="sm" variant="outline" onClick={() => approve(row.original)}>
                            <Check className="h-3.5 w-3.5" /> Approve
                        </Button>
                        <Button size="sm" variant="outline" onClick={() => { rejectForm.reset(); setRejecting(row.original); }}>
                            <X className="h-3.5 w-3.5" /> Reject
                        </Button>
                    </div>
                ) : null,
        },
    ];

    return (
        <AppLayout
            title={`Category history — ${patient.name}`}
            description={`${patient.mrn} · Every category change is recorded; restricted categories may need a sponsor or approval.`}
            breadcrumbs={[
                { label: 'Patients', href: url('patients') },
                { label: patient.mrn, href: url(`patients/${patient.id}`) },
                { label: 'Category history' },
            ]}
        >
            {flash?.success && (
                <div className="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                    {flash.success}
                </div>
            )}
            {form.errors.patient_category_id && (
                <div className="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                    {form.errors.patient_category_id}
                </div>
            )}

            <div className="grid max-w-6xl grid-cols-1 gap-6 lg:grid-cols-3">
                <section className="space-y-6">
                    <div className="rounded-lg border bg-white p-6 shadow-sm">
                        <h2 className="mb-3 flex items-center gap-2 text-sm font-semibold">
                            <Tag className="h-4 w-4 text-[#0d4f43]" /> Current category
                        </h2>
                        <div className="text-lg font-semibold">{patient.category ?? '—'}</div>
                        <p className="mt-1 text-xs text-muted-foreground">
                            Category changes only happen through this page — they are audited
                            and, for restricted categories, may need approval or a sponsor.
                        </p>
                    </div>

                    {can('B1.9.edit') && (
                        <form onSubmit={submit} className="space-y-4 rounded-lg border bg-white p-6 shadow-sm">
                            <h2 className="text-sm font-semibold">Change category</h2>
                            <FormField label="New category" required error={form.errors.patient_category_id}>
                                <select className={selectClass} value={form.data.patient_category_id}
                                    onChange={(e) => form.setData('patient_category_id', e.target.value)}>
                                    <option value="">—</option>
                                    {categories
                                        .filter((c) => String(c.id) !== String(patient.category_id))
                                        .map((c) => (
                                            <option key={c.id} value={c.id}>
                                                {c.name}
                                                {c.requires_sponsor ? ' (needs sponsor)' : ''}
                                                {c.requires_approval ? ' (needs approval)' : ''}
                                            </option>
                                        ))}
                                </select>
                            </FormField>
                            {selected?.requires_approval && (
                                <p className="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                                    This category requires approval — the change stays pending
                                    until an approver signs off.
                                </p>
                            )}
                            {selected?.requires_sponsor && (
                                <p className="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-800">
                                    This category requires a linked sponsor (B1.8) — requests
                                    are rejected until a sponsor is on file.
                                </p>
                            )}
                            <FormField label="Reason" required error={form.errors.reason}>
                                <Input value={form.data.reason} placeholder="e.g. Employer coverage confirmed"
                                    onChange={(e) => form.setData('reason', e.target.value)} />
                            </FormField>
                            <Button type="submit" size="sm" disabled={form.processing}>
                                {form.processing ? 'Submitting…'
                                    : selected?.requires_approval ? 'Submit for approval' : 'Change category'}
                            </Button>
                        </form>
                    )}
                </section>

                <section className="rounded-lg border bg-white p-6 shadow-sm lg:col-span-2">
                    <h2 className="mb-4 flex items-center gap-2 text-sm font-semibold">
                        <History className="h-4 w-4 text-[#0d4f43]" /> Change history
                    </h2>
                    <DataTable columns={columns} data={changes}
                        searchPlaceholder="Search history…"
                        emptyTitle="No changes yet" emptyDescription="Category changes appear here once made." />
                </section>
            </div>

            <Dialog open={Boolean(rejecting)} onOpenChange={(open) => !open && setRejecting(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Reject change to “{rejecting?.to}”?</DialogTitle>
                        <DialogDescription>
                            The patient keeps the current category. Optionally note why.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Rejection reason" error={rejectForm.errors.rejection_reason}>
                        <Input value={rejectForm.data.rejection_reason}
                            onChange={(e) => rejectForm.setData('rejection_reason', e.target.value)} />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setRejecting(null)}>Cancel</Button>
                        <Button variant="destructive" onClick={reject} disabled={rejectForm.processing}>
                            Reject change
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
