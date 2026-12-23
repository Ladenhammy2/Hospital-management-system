import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { Eye, FilePlus2, PackageCheck, Pencil, ShoppingCart, Wallet } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { ActionButton, Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { DateRangePicker } from '@/src/components/ui/inputs';
import { EmptyState } from '@/src/components/ui/feedback';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatCurrency, formatDate, formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const STATUS_OPTS = [
    { value: '', label: 'All statuses' },
    { value: 'draft', label: 'Draft' },
    { value: 'pending_approval', label: 'Pending approval' },
    { value: 'approved', label: 'Approved' },
    { value: 'sent', label: 'Sent to supplier' },
    { value: 'part_received', label: 'Part received' },
    { value: 'received', label: 'Received' },
    { value: 'closed', label: 'Closed' },
    { value: 'cancelled', label: 'Cancelled' },
];

const statusVariant = {
    draft: 'outline', pending_approval: 'warning', approved: 'info',
    sent: 'secondary', part_received: 'warning', received: 'success',
    closed: 'outline', cancelled: 'destructive',
};

/** B10.2 — purchase orders: the supplier commitment. Approval carries
 *  Z-4 (someone else) + Z-5 (your limit must cover the total). */
export default function Orders({ rows, filters, stats }) {
    const { can } = usePermissions();
    const [q, setQ] = useState(filters.q || '');
    const [status, setStatus] = useState(filters.status || '');

    const applyFilters = (over = {}) => router.get(url('procurement/orders'), {
        q: over.q ?? q, status: over.status ?? status,
        from: 'from' in over ? (over.from || undefined) : (filters?.from || undefined),
        to: 'to' in over ? (over.to || undefined) : (filters?.to || undefined),
    }, { preserveState: true, preserveScroll: true });

    const columns = [
        {
            accessorKey: 'number', header: 'PO',
            cell: ({ row }) => (
                <Link href={url(`procurement/orders/${row.original.id}`)}
                    className="font-mono text-xs font-semibold text-primary hover:underline">
                    {row.original.number}
                </Link>
            ),
        },
        { accessorKey: 'supplier', header: 'Supplier' },
        { accessorKey: 'store', header: 'Store', cell: ({ getValue }) => <Badge variant="outline">{getValue()}</Badge> },
        { accessorKey: 'items', header: 'Lines' },
        { accessorKey: 'total', header: 'Total', cell: ({ getValue }) => <MoneyDisplay amount={getValue()} /> },
        {
            accessorKey: 'expected_on', header: 'Expected',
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
            id: 'actions', header: 'Actions',
            cell: ({ row }) => (
                <div className="flex items-center justify-end gap-1">
                    {['draft', 'pending_approval'].includes(row.original.status) && can('B10.2.edit') && (
                        <ActionButton label="Edit" href={url(`procurement/orders/${row.original.id}/edit`)}>
                            <Pencil className="h-4 w-4" />
                        </ActionButton>
                    )}
                    <ActionButton label="View" href={url(`procurement/orders/${row.original.id}`)}>
                        <Eye className="h-4 w-4" />
                    </ActionButton>
                </div>
            ),
        },
    ];

    return (
        <AppLayout
            title="Purchase orders"
            description="Supplier commitments — approval is limited by your B10.2 limit_value (Z-5)."
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Purchase orders' }]}
        >
            <div className="mb-4 grid grid-cols-3 gap-4">
                <StatCard title="Awaiting approval" value={stats.awaiting_approval} icon={ShoppingCart} />
                <StatCard title="Receivable" value={stats.receivable} icon={PackageCheck} />
                <StatCard title="Open order value" value={formatCurrency(stats.open_value)} icon={Wallet} />
            </div>

            <Section title="Orders"
                description="Draft → approval → sent → receiving → received → closed."
                actions={can('B10.2.create') && (
                    <Button size="sm" asChild>
                        <Link href={url('procurement/orders/new')}><FilePlus2 className="h-4 w-4" /> New order</Link>
                    </Button>
                )}>
                <div className="mb-3 flex flex-wrap items-center gap-2">
                    <input value={q} onChange={(e) => setQ(e.target.value)}
                        onKeyDown={(e) => e.key === 'Enter' && applyFilters()}
                        placeholder="PO number or supplier…"
                        className="h-9 w-56 rounded-md border border-input bg-white px-3 text-sm shadow-sm" />
                    <SearchableSelect value={status} onChange={(v) => { setStatus(v); applyFilters({ status: v }); }}
                        options={STATUS_OPTS} className="w-52" />
                    <DateRangePicker className="w-72" value={{ from: filters?.from ?? '', to: filters?.to ?? '' }}
                        onChange={(r) => applyFilters({ from: r.from, to: r.to })} />
                    <Button variant="outline" onClick={() => applyFilters()}>Search</Button>
                </div>

                {rows.length === 0 ? (
                    <EmptyState icon={ShoppingCart} title="No purchase orders"
                        description="Convert an approved requisition or raise a standalone order." />
                ) : (
                    <DataTable columns={columns} data={rows} pageSize={15} searchPlaceholder="Filter…" />
                )}
            </Section>
        </AppLayout>
    );
}
