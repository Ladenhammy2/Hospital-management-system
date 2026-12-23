import { Link, router } from '@inertiajs/react';
import { ArrowDownLeft, ArrowUpRight, FilePlus2, Repeat } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { EmptyState } from '@/src/components/ui/feedback';
import { DateRangePicker } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDateTime, formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const statusVariant = {
    draft: 'outline', dispatched: 'info', received: 'success',
    part_received: 'warning', cancelled: 'destructive',
};

/** B10.7 — the transfer worklist. Rows are scoped to the actor's
 *  assigned stores: 'out' leaves one of mine, 'in' is heading to one
 *  of mine and awaits my custody confirmation. */
export default function Index({ transfers, filters }) {
    const { can } = usePermissions();

    const apply = (over = {}) => router.get(url('transfers'), {
        from: 'from' in over ? (over.from || undefined) : (filters?.from || undefined),
        to: 'to' in over ? (over.to || undefined) : (filters?.to || undefined),
    }, { preserveState: true, preserveScroll: true });

    const inTransit = transfers.filter((t) => t.status === 'dispatched' && t.direction === 'in').length;

    const columns = [
        {
            accessorKey: 'number', header: 'Transfer',
            cell: ({ row }) => (
                <Link href={url(`transfers/${row.original.id}`)}
                    className="font-mono text-xs font-semibold text-blue-700 hover:underline">
                    {row.original.number}
                </Link>
            ),
        },
        {
            accessorKey: 'direction', header: '',
            cell: ({ getValue }) => getValue() === 'in'
                ? <Badge variant="info" className="gap-1"><ArrowDownLeft className="h-3 w-3" />IN</Badge>
                : <Badge variant="outline" className="gap-1"><ArrowUpRight className="h-3 w-3" />OUT</Badge>,
        },
        {
            id: 'route', header: 'Route',
            cell: ({ row }) => (
                <span className="text-sm">
                    {row.original.source} <span className="text-muted-foreground">→</span> {row.original.destination}
                </span>
            ),
        },
        { accessorKey: 'lines', header: 'Lines' },
        {
            accessorKey: 'requested_qty', header: 'Qty',
            cell: ({ getValue }) => <span className="font-mono">{formatNumber(getValue())}</span>,
        },
        { accessorKey: 'created_by', header: 'Raised by' },
        { accessorKey: 'dispatched_by', header: 'Dispatched by', cell: ({ getValue }) => getValue() ?? '—' },
        { accessorKey: 'received_by', header: 'Received by', cell: ({ getValue }) => getValue() ?? '—' },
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
            cell: ({ row }) => (
                <div className="flex justify-end">
                    <Button size="sm" variant="outline" asChild>
                        <Link href={url(`transfers/${row.original.id}`)}>Open</Link>
                    </Button>
                </div>
            ),
        },
    ];

    return (
        <AppLayout
            title="Stock transfers"
            description="Custody handoffs between stores — dispatch is the source side, receive the destination side (Z-4)."
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Transfers' }]}
        >
            <div className="mb-4 grid grid-cols-3 gap-4">
                <StatCard title="Total transfers" value={transfers.length} icon={Repeat} />
                <StatCard title="Awaiting my receipt" value={inTransit} icon={ArrowDownLeft} />
                <StatCard title="Drafts" value={transfers.filter((t) => t.status === 'draft').length} icon={FilePlus2} />
            </div>

            <Section title="Transfers" description="Draft → dispatched → received. Short receipts land part_received with a reasoned write-off."
                actions={can('B10.7.create') && (
                    <Button size="sm" asChild>
                        <Link href={url('transfers/new')}><FilePlus2 className="h-4 w-4" /> New transfer</Link>
                    </Button>
                )}>
                <div className="mb-3 flex flex-wrap items-center gap-2">
                    <DateRangePicker className="w-72" value={{ from: filters?.from ?? '', to: filters?.to ?? '' }}
                        onChange={(r) => apply({ from: r.from, to: r.to })} />
                    {(filters?.from || filters?.to) && (
                        <span className="text-xs text-muted-foreground">Scoped to the picked window — clear it for the latest 200.</span>
                    )}
                </div>

                {transfers.length === 0 ? (
                    <EmptyState icon={Repeat} title="No transfers"
                        description="Transfers move stock between stores you're assigned to." />
                ) : (
                    <DataTable columns={columns} data={transfers} pageSize={15} searchPlaceholder="Filter…" />
                )}
            </Section>
        </AppLayout>
    );
}
