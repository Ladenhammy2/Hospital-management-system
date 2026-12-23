import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { Banknote, CreditCard, Wallet } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { DateRangePicker } from '@/src/components/ui/inputs';
import { EmptyState } from '@/src/components/ui/feedback';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatCurrency, formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const STATUS_OPTS = [
    { value: 'open', label: 'Open (unpaid + part-paid)' },
    { value: 'unpaid', label: 'Unpaid' },
    { value: 'part_paid', label: 'Part-paid' },
    { value: 'paid', label: 'Paid' },
    { value: 'cancelled', label: 'Cancelled' },
    { value: 'all', label: 'All' },
];

const statusVariant = { unpaid: 'warning', part_paid: 'info', paid: 'success', cancelled: 'destructive' };

/** B9.3 — payment collection worklist. Open invoices raised anywhere
 *  in the branch (pharmacy dispenses, counter sales…) land here for a
 *  cashier to settle. Server-side scoping (S-2): only this branch's
 *  invoices resolve; cross-branch ids 404 at the binding layer. */
export default function PaymentsIndex({ rows, filters, stats }) {
    const { can } = usePermissions();
    const [q, setQ] = useState(filters.q || '');
    const [status, setStatus] = useState(filters.status || 'open');

    const applyFilters = (over = {}) => router.get(url('payments'), {
        q: over.q ?? q, status: over.status ?? status,
        // 'from' present in over = an explicit change (clearing included).
        from: 'from' in over ? (over.from || undefined) : (filters.from || undefined),
        to: 'to' in over ? (over.to || undefined) : (filters.to || undefined),
    }, { preserveState: true, preserveScroll: true });

    const columns = [
        {
            accessorKey: 'number', header: 'Invoice',
            cell: ({ row }) => (
                <Link href={url(`payments/invoices/${row.original.id}`)}
                    className="font-mono text-xs font-semibold text-primary hover:underline">
                    {row.original.number}
                </Link>
            ),
        },
        {
            accessorKey: 'patient', header: 'Patient / Buyer',
            cell: ({ row }) => (
                <div>
                    <div className="font-medium">{row.original.patient}</div>
                    {row.original.mrn && (
                        <div className="text-xs text-muted-foreground font-mono">{row.original.mrn}</div>
                    )}
                </div>
            ),
        },
        {
            accessorKey: 'source', header: 'Source',
            cell: ({ getValue }) => <Badge variant="outline" className="capitalize">{getValue()}</Badge>,
        },
        {
            accessorKey: 'raised_at', header: 'Raised',
            cell: ({ getValue }) => <span className="text-sm">{formatDateTime(getValue())}</span>,
        },
        {
            accessorKey: 'total', header: 'Total',
            cell: ({ getValue }) => <MoneyDisplay amount={getValue()} />,
        },
        {
            accessorKey: 'paid', header: 'Paid',
            cell: ({ getValue }) => <MoneyDisplay amount={getValue()} />,
        },
        {
            accessorKey: 'due', header: 'Due',
            cell: ({ getValue }) => (
                <MoneyDisplay amount={getValue()}
                    className={getValue() > 0 ? 'font-semibold text-amber-700' : 'text-emerald-700'} />
            ),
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
            cell: ({ row }) => can('B9.3.create') && row.original.due > 0 && row.original.status !== 'cancelled' && (
                <div className="flex justify-end">
                    <Button size="sm" asChild>
                        <Link href={url(`payments/invoices/${row.original.id}`)}>
                            <Banknote className="h-4 w-4" /> Collect
                        </Link>
                    </Button>
                </div>
            ),
        },
    ];

    return (
        <AppLayout
            title="Payment collection"
            description="Settle open invoices — payments lock the row server-side (V-9) and every receipt is audited (U-2)."
            breadcrumbs={[{ label: 'Billing' }, { label: 'Payments' }]}
        >
            <div className="mb-4 grid grid-cols-3 gap-4">
                <StatCard title="Open invoices" value={stats.open} icon={Wallet} />
                <StatCard title="Outstanding" value={formatCurrency(stats.outstanding)} icon={CreditCard} />
                <StatCard title="Collected today" value={formatCurrency(stats.today)} icon={Banknote} />
            </div>

            <Section title="Invoice worklist"
                description="Unpaid and part-paid self-pay invoices. Sponsor-papered bills settle under Billing → Later Billing.">
                <div className="mb-3 flex flex-wrap items-center gap-2">
                    <input value={q} onChange={(e) => setQ(e.target.value)}
                        onKeyDown={(e) => e.key === 'Enter' && applyFilters()}
                        placeholder="Invoice no, patient name or MRN…"
                        className="h-9 w-72 rounded-md border border-input bg-white px-3 text-sm shadow-sm" />
                    <SearchableSelect value={status} onChange={(v) => { setStatus(v); applyFilters({ status: v }); }}
                        options={STATUS_OPTS} className="w-56" />
                    <DateRangePicker className="w-72" value={{ from: filters.from ?? '', to: filters.to ?? '' }}
                        onChange={(r) => applyFilters({ from: r.from, to: r.to })} />
                    <Button variant="outline" onClick={() => applyFilters()}>Search</Button>
                </div>

                {rows.length === 0 ? (
                    <EmptyState icon={Wallet} title="No invoices found"
                        description={status === 'open'
                            ? 'No unpaid or part-paid invoices in this branch right now.'
                            : 'Nothing matches the current filters.'} />
                ) : (
                    <DataTable columns={columns} data={rows} pageSize={15}
                        searchPlaceholder="Filter…" />
                )}
            </Section>
        </AppLayout>
    );
}
