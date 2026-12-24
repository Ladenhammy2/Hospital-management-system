import { Link, router } from '@inertiajs/react';
import { FilePlus2, PackageMinus, Send, Wallet } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { EmptyState } from '@/src/components/ui/feedback';
import { DateRangePicker } from '@/src/components/ui/inputs';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const statusVariant = { draft: 'outline', dispatched: 'info', cancelled: 'destructive' };
const creditVariant = { open: 'warning', part_settled: 'info', settled: 'success', none: 'outline' };

/** B10.11 — the returns-to-supplier worklist, scoped to the actor's
 *  assigned stores (I-9). Draft → dispatched (Z-4) → credit settles
 *  against supplier invoices, a refund stamp, or a write-off. */
export default function Index({ returns, filters }) {
    const { can } = usePermissions();

    const apply = (over = {}) => router.get(url('supplier-returns'), {
        from: 'from' in over ? (over.from || undefined) : (filters?.from || undefined),
        to: 'to' in over ? (over.to || undefined) : (filters?.to || undefined),
    }, { preserveState: true, preserveScroll: true });

    const openCredit = returns.reduce((s, r) => s + (r.status === 'dispatched' && r.credit_status !== 'settled' ? r.credit_total : 0), 0);

    const columns = [
        {
            accessorKey: 'number', header: 'Return',
            cell: ({ row }) => (
                <Link href={url(`supplier-returns/${row.original.id}`)}
                    className="font-mono text-xs font-semibold text-blue-700 hover:underline">
                    {row.original.number}
                </Link>
            ),
        },
        { accessorKey: 'supplier', header: 'Supplier' },
        { accessorKey: 'store', header: 'Store' },
        { accessorKey: 'lines', header: 'Lines' },
        {
            accessorKey: 'credit_total', header: 'Credit',
            cell: ({ getValue }) => getValue() > 0 ? <MoneyDisplay amount={getValue()} /> : '—',
        },
        {
            accessorKey: 'credit_status', header: 'Credit status',
            cell: ({ getValue }) => getValue() === 'none' ? '—' : (
                <Badge variant={creditVariant[getValue()] ?? 'outline'}>{getValue().replace('_', ' ')}</Badge>
            ),
        },
        { accessorKey: 'created_by', header: 'Raised by' },
        { accessorKey: 'dispatched_by', header: 'Dispatched by', cell: ({ getValue }) => getValue() ?? '—' },
        {
            accessorKey: 'created_at', header: 'Raised',
            cell: ({ getValue }) => <span className="text-sm">{formatDateTime(getValue())}</span>,
        },
        {
            accessorKey: 'status', header: 'Status',
            cell: ({ getValue }) => (
                <Badge variant={statusVariant[getValue()] ?? 'outline'}>{getValue()}</Badge>
            ),
        },
        {
            id: 'actions', header: '',
            cell: ({ row }) => (
                <div className="flex justify-end">
                    <Button size="sm" variant="outline" asChild>
                        <Link href={url(`supplier-returns/${row.original.id}`)}>Open</Link>
                    </Button>
                </div>
            ),
        },
    ];

    return (
        <AppLayout
            title="Returns to supplier"
            description="Post-receipt exits back to the vendor — dispatch is a second-user act (Z-4), the credit settles against his invoices."
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Supplier returns' }]}
        >
            <div className="mb-4 grid grid-cols-3 gap-4">
                <StatCard title="Total returns" value={returns.length} icon={PackageMinus} />
                <StatCard title="Drafts" value={returns.filter((r) => r.status === 'draft').length} icon={FilePlus2} />
                <StatCard title="Open credit" value={<MoneyDisplay amount={openCredit} />} icon={Wallet} />
            </div>

            <Section title="Returns" description="Draft → dispatched (batch-pinned legs) → credit settled. Cancelled drafts keep their reason."
                actions={can('B10.11.create') && (
                    <Button size="sm" asChild>
                        <Link href={url('supplier-returns/new')}><FilePlus2 className="h-4 w-4" /> New return</Link>
                    </Button>
                )}>
                <div className="mb-3 flex flex-wrap items-center gap-2">
                    <DateRangePicker className="w-72" value={{ from: filters?.from ?? '', to: filters?.to ?? '' }}
                        onChange={(r) => apply({ from: r.from, to: r.to })} />
                    {(filters?.from || filters?.to) && (
                        <span className="text-xs text-muted-foreground">Scoped to the picked window — clear it for the latest 200.</span>
                    )}
                </div>

                {returns.length === 0 ? (
                    <EmptyState icon={Send} title="No returns"
                        description="Returns send received stock back to the supplier — anchored to GRN lines or picked ad-hoc from a store." />
                ) : (
                    <DataTable columns={columns} data={returns} pageSize={15} searchPlaceholder="Filter…" />
                )}
            </Section>
        </AppLayout>
    );
}
