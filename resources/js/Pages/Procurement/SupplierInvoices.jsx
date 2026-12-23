import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { Ban, CheckCircle2, Eye, FilePlus2, Pencil, ReceiptText, TriangleAlert } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { ActionButton, Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { DateRangePicker } from '@/src/components/ui/inputs';
import { EmptyState } from '@/src/components/ui/feedback';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs';
import { FormField } from '@/src/components/ui/forms';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDate, formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const STATUS_OPTS = [
    { value: '', label: 'All statuses' },
    { value: 'pending_match', label: 'Pending match' },
    { value: 'matched', label: 'Matched' },
    { value: 'variance', label: 'Variance' },
    { value: 'paid', label: 'Paid' },
    { value: 'cancelled', label: 'Cancelled' },
];

const statusVariant = {
    pending_match: 'warning', matched: 'success', variance: 'destructive',
    paid: 'outline', cancelled: 'secondary',
};
const verdictVariant = { matched: 'success', qty_variance: 'warning', price_variance: 'warning', unmatched: 'destructive' };

/** B10.4 — supplier invoices + the I-7 three-way match. Variance
 *  needs a second user's sign-off (Z-4) — the enterer can't confirm
 *  their own mismatch. The pay-out leg is a documented deferral. */
export default function SupplierInvoices({ rows, filters, stats }) {
    const { can } = usePermissions();
    const [q, setQ] = useState(filters.q || '');
    const [status, setStatus] = useState(filters.status || '');
    const [detail, setDetail] = useState(null);
    const [cancelTarget, setCancelTarget] = useState(null);
    const [cancelReason, setCancelReason] = useState('');

    const applyFilters = (over = {}) => router.get(url('procurement/invoices'), {
        q: over.q ?? q, status: over.status ?? status,
        from: 'from' in over ? (over.from || undefined) : (filters?.from || undefined),
        to: 'to' in over ? (over.to || undefined) : (filters?.to || undefined),
    }, { preserveState: true, preserveScroll: true });

    const confirm = (id) => router.post(url(`procurement/invoices/${id}/confirm`), {}, { preserveScroll: true });
    const cancel = () => router.post(url(`procurement/invoices/${cancelTarget.id}/cancel`), {
        reason: cancelReason,
    }, { preserveScroll: true, onSuccess: () => { setCancelTarget(null); setCancelReason(''); } });

    const columns = [
        {
            accessorKey: 'number', header: 'Our ref',
            cell: ({ row }) => (
                <Link href={url(`procurement/invoices/${row.original.id}`)}
                    className="font-mono text-xs font-semibold text-primary hover:underline">
                    {row.original.number}
                </Link>
            ),
        },
        {
            accessorKey: 'invoice_no', header: 'Supplier invoice',
            cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}</span>,
        },
        { accessorKey: 'supplier', header: 'Supplier' },
        { accessorKey: 'po', header: 'PO', cell: ({ getValue }) => (getValue() ? <span className="font-mono text-xs">{getValue()}</span> : '—') },
        { accessorKey: 'invoice_date', header: 'Dated', cell: ({ getValue }) => formatDate(getValue()) },
        { accessorKey: 'total', header: 'Total', cell: ({ getValue }) => <MoneyDisplay amount={getValue()} /> },
        {
            accessorKey: 'due', header: 'Due',
            cell: ({ getValue }) => (
                <MoneyDisplay amount={getValue()}
                    className={getValue() > 0 ? 'font-semibold text-amber-700' : 'text-emerald-700'} />
            ),
        },
        {
            accessorKey: 'status', header: 'Match',
            cell: ({ row }) => (
                <button type="button" onClick={() => row.original.match_detail && setDetail(row.original)}
                    className={row.original.match_detail ? 'cursor-pointer' : 'cursor-default'}>
                    <Badge variant={statusVariant[row.original.status] ?? 'outline'}>
                        {row.original.status.replace('_', ' ')}
                    </Badge>
                </button>
            ),
        },
        {
            id: 'actions', header: 'Actions',
            cell: ({ row }) => {
                const r = row.original;
                return (
                    <div className="flex items-center justify-end gap-1">
                        <ActionButton label="View" href={url(`procurement/invoices/${r.id}`)}>
                            <Eye className="h-4 w-4" />
                        </ActionButton>
                        {r.editable && can('B10.4.edit') && (
                            <ActionButton label="Edit" href={url(`procurement/invoices/${r.id}/edit`)}>
                                <Pencil className="h-4 w-4" />
                            </ActionButton>
                        )}
                        {r.editable && can('B10.4.void') && (
                            <ActionButton label="Cancel" destructive onClick={() => setCancelTarget(r)}>
                                <Ban className="h-4 w-4" />
                            </ActionButton>
                        )}
                        {r.status === 'variance' && can('B10.4.approve') && !r.own_entry && (
                            <ActionButton label="Confirm variance" onClick={() => confirm(r.id)}>
                                <CheckCircle2 className="h-4 w-4" />
                            </ActionButton>
                        )}
                    </div>
                );
            },
        },
    ];

    return (
        <AppLayout
            title="Supplier invoices"
            description="Three-way match (I-7): invoiced qty vs goods received vs the agreed price."
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Supplier invoices' }]}
        >
            <div className="mb-4 grid grid-cols-2 gap-4 sm:grid-cols-3">
                <StatCard title="Variance pending sign-off" value={stats.variance} icon={TriangleAlert} />
                <StatCard title="Matched" value={stats.matched} icon={CheckCircle2} />
            </div>

            <Section title="Invoices"
                description="Enter the supplier's bill — the match verdict lands automatically."
                actions={can('B10.4.create') && (
                    <Button size="sm" asChild>
                        <Link href={url('procurement/invoices/new')}><FilePlus2 className="h-4 w-4" /> Enter invoice</Link>
                    </Button>
                )}>
                <div className="mb-3 flex flex-wrap items-center gap-2">
                    <input value={q} onChange={(e) => setQ(e.target.value)}
                        onKeyDown={(e) => e.key === 'Enter' && applyFilters()}
                        placeholder="Invoice no or supplier…"
                        className="h-9 w-56 rounded-md border border-input bg-white px-3 text-sm shadow-sm" />
                    <SearchableSelect value={status} onChange={(v) => { setStatus(v); applyFilters({ status: v }); }}
                        options={STATUS_OPTS} className="w-48" />
                    <DateRangePicker className="w-72" value={{ from: filters?.from ?? '', to: filters?.to ?? '' }}
                        onChange={(r) => applyFilters({ from: r.from, to: r.to })} />
                    <Button variant="outline" onClick={() => applyFilters()}>Search</Button>
                </div>

                {rows.length === 0 ? (
                    <EmptyState icon={ReceiptText} title="No supplier invoices"
                        description="Enter the supplier's bill after goods are received — the match runs automatically." />
                ) : (
                    <DataTable columns={columns} data={rows} pageSize={15} searchPlaceholder="Filter…" />
                )}
            </Section>

            <Dialog open={!!cancelTarget} onOpenChange={(o) => !o && setCancelTarget(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Cancel {cancelTarget?.number}</DialogTitle>
                        <DialogDescription>
                            A bill entered wrongly or never owed — the reason is mandatory and audited (U-2).
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Cancellation reason" required>
                        <textarea value={cancelReason} onChange={(e) => setCancelReason(e.target.value)}
                            rows={3} className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm" />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setCancelTarget(null)}>Back</Button>
                        <Button variant="destructive" disabled={cancelReason.trim().length < 3} onClick={cancel}>
                            Cancel invoice
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={!!detail} onOpenChange={(o) => !o && setDetail(null)}>
                <DialogContent className="max-w-3xl">
                    <DialogHeader>
                        <DialogTitle>Match detail — {detail?.number}</DialogTitle>
                        <DialogDescription>PO line ↔ GRN received ↔ invoiced; price vs the agreed PO price.</DialogDescription>
                    </DialogHeader>
                    {detail?.match_detail && (
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b text-left text-xs text-muted-foreground">
                                    <th className="pb-2">PO qty</th>
                                    <th className="pb-2">GRN qty</th>
                                    <th className="pb-2">Invoiced qty</th>
                                    <th className="pb-2">PO price</th>
                                    <th className="pb-2">Invoiced</th>
                                    <th className="pb-2">Verdict</th>
                                </tr>
                            </thead>
                            <tbody>
                                {detail.match_detail.map((d, i) => (
                                    <tr key={i} className="border-b last:border-0">
                                        <td className="py-2 font-mono">{d.po_qty != null ? formatNumber(d.po_qty) : '—'}</td>
                                        <td className="py-2 font-mono">{formatNumber(d.grn_qty)}</td>
                                        <td className="py-2 font-mono">{formatNumber(d.sinv_qty)}</td>
                                        <td className="py-2">{d.po_price != null ? <MoneyDisplay amount={d.po_price} /> : '—'}</td>
                                        <td className="py-2"><MoneyDisplay amount={d.sinv_price} /></td>
                                        <td className="py-2"><Badge variant={verdictVariant[d.verdict] ?? 'outline'}>{d.verdict.replace('_', ' ')}</Badge></td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
