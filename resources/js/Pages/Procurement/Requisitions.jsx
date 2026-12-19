import { useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import { CheckCircle2, ClipboardList, FilePlus2, Send, XCircle } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs';
import { EmptyState } from '@/src/components/ui/feedback';
import { FormField } from '@/src/components/ui/forms';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDate, formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const STATUS_OPTS = [
    { value: '', label: 'All statuses' },
    { value: 'draft', label: 'Draft' },
    { value: 'submitted', label: 'Submitted' },
    { value: 'approved', label: 'Approved' },
    { value: 'rejected', label: 'Rejected' },
    { value: 'converted', label: 'Converted to PO' },
];

const statusVariant = {
    draft: 'outline', submitted: 'info', approved: 'success',
    rejected: 'destructive', converted: 'secondary',
};

/** B10.1 — purchase requisitions: the store asks for stock.
 *  Approving is a Z-4 act — the requester can never approve their
 *  own document (enforced server-side; the button hides only as a
 *  convenience). */
export default function Requisitions({ rows, filters, stats }) {
    const { can } = usePermissions();
    const { auth } = usePage().props;
    const [q, setQ] = useState(filters.q || '');
    const [status, setStatus] = useState(filters.status || '');
    const [rejectTarget, setRejectTarget] = useState(null);
    const [rejectReason, setRejectReason] = useState('');

    const applyFilters = (over = {}) => router.get(url('procurement/requisitions'), {
        q: over.q ?? q, status: over.status ?? status,
    }, { preserveState: true, preserveScroll: true });

    const submit = (id) => router.post(url(`procurement/requisitions/${id}/submit`), {}, { preserveScroll: true });
    const approve = (id) => router.post(url(`procurement/requisitions/${id}/approve`), {}, { preserveScroll: true });
    const reject = () => router.post(url(`procurement/requisitions/${rejectTarget.id}/reject`), {
        reason: rejectReason,
    }, { preserveScroll: true, onSuccess: () => { setRejectTarget(null); setRejectReason(''); } });

    const columns = [
        {
            accessorKey: 'number', header: 'Requisition',
            cell: ({ getValue }) => <span className="font-mono text-xs font-semibold">{getValue()}</span>,
        },
        { accessorKey: 'store', header: 'Store', cell: ({ getValue }) => <Badge variant="outline">{getValue()}</Badge> },
        { accessorKey: 'requested_by', header: 'Requested by' },
        { accessorKey: 'items', header: 'Lines' },
        {
            accessorKey: 'needed_by', header: 'Needed by',
            cell: ({ getValue }) => (getValue() ? formatDate(getValue()) : '—'),
        },
        {
            accessorKey: 'created_at', header: 'Raised',
            cell: ({ getValue }) => <span className="text-sm">{formatDateTime(getValue())}</span>,
        },
        {
            accessorKey: 'status', header: 'Status',
            cell: ({ getValue }) => (
                <Badge variant={statusVariant[getValue()] ?? 'outline'}>
                    {getValue().replace('_', ' ')}
                </Badge>
            ),
        },
        {
            id: 'actions', header: '',
            cell: ({ row }) => {
                const r = row.original;
                return (
                    <div className="flex justify-end gap-2">
                        {r.status === 'draft' && can('B10.1.create') && (
                            <Button size="sm" variant="outline" onClick={() => submit(r.id)}>
                                <Send className="h-4 w-4" /> Submit
                            </Button>
                        )}
                        {r.status === 'submitted' && can('B10.1.approve') && (r.requested_by_id !== auth.user.id || can('B10.1S.approve')) && (
                            <>
                                <Button size="sm" onClick={() => approve(r.id)}>
                                    <CheckCircle2 className="h-4 w-4" /> Approve
                                </Button>
                                <Button size="sm" variant="destructive" onClick={() => setRejectTarget(r)}>
                                    <XCircle className="h-4 w-4" />
                                </Button>
                            </>
                        )}
                    </div>
                );
            },
        },
    ];

    return (
        <AppLayout
            title="Purchase requisitions"
            description="Stores raise needs here; approval (Z-4) converts them into purchasable commitments."
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Requisitions' }]}
        >
            <div className="mb-4 grid grid-cols-3 gap-4">
                <StatCard title="Awaiting approval" value={stats.submitted} icon={ClipboardList} />
                <StatCard title="Drafts" value={stats.draft} icon={FilePlus2} />
                <StatCard title="Approved (not yet ordered)" value={stats.approved} icon={CheckCircle2} />
            </div>

            <Section title="Requisitions"
                description="Draft → submitted → approved → converted to a purchase order."
                actions={can('B10.1.create') && (
                    <Button size="sm" asChild>
                        <Link href={url('procurement/requisitions/new')}><FilePlus2 className="h-4 w-4" /> New requisition</Link>
                    </Button>
                )}>
                <div className="mb-3 flex flex-wrap items-center gap-2">
                    <input value={q} onChange={(e) => setQ(e.target.value)}
                        onKeyDown={(e) => e.key === 'Enter' && applyFilters()}
                        placeholder="PRQ number…"
                        className="h-9 w-56 rounded-md border border-input bg-white px-3 text-sm shadow-sm" />
                    <SearchableSelect value={status} onChange={(v) => { setStatus(v); applyFilters({ status: v }); }}
                        options={STATUS_OPTS} className="w-48" />
                    <Button variant="outline" onClick={() => applyFilters()}>Search</Button>
                </div>

                {rows.length === 0 ? (
                    <EmptyState icon={ClipboardList} title="No requisitions"
                        description="Raise one when a store needs stock that purchasing must source." />
                ) : (
                    <DataTable columns={columns} data={rows} pageSize={15} searchPlaceholder="Filter…" />
                )}
            </Section>

            <Dialog open={!!rejectTarget} onOpenChange={(o) => !o && setRejectTarget(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Reject {rejectTarget?.number}</DialogTitle>
                        <DialogDescription>A reason is mandatory — it's audited (U-2).</DialogDescription>
                    </DialogHeader>
                    <FormField label="Rejection reason" required>
                        <textarea value={rejectReason} onChange={(e) => setRejectReason(e.target.value)}
                            rows={3} className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm" />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setRejectTarget(null)}>Back</Button>
                        <Button variant="destructive" disabled={rejectReason.trim().length < 3} onClick={reject}>
                            Reject requisition
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
