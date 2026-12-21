import { Link } from '@inertiajs/react';
import { ClipboardList, FilePlus2, Inbox, Send } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { EmptyState } from '@/src/components/ui/feedback';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDate, formatDateTime, formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const statusVariant = {
    draft: 'outline', submitted: 'info', approved: 'success', rejected: 'destructive',
    issued: 'success', part_issued: 'warning', closed: 'secondary', cancelled: 'destructive',
};

/** B10.8 — the indent worklist. 'dept' rows are from MY departments;
 *  'store' rows land on MY stores' fulfilment queue. */
export default function Index({ indents }) {
    const { can } = usePermissions();
    const pendingStore = indents.filter((i) => i.side === 'store' && i.status === 'submitted').length;

    const columns = [
        {
            accessorKey: 'number', header: 'Indent',
            cell: ({ row }) => (
                <Link href={url(`indents/${row.original.id}`)}
                    className="font-mono text-xs font-semibold text-blue-700 hover:underline">
                    {row.original.number}
                </Link>
            ),
        },
        {
            accessorKey: 'side', header: '',
            cell: ({ getValue }) => getValue() === 'store'
                ? <Badge variant="info" className="gap-1"><Inbox className="h-3 w-3" />STORE</Badge>
                : <Badge variant="outline" className="gap-1"><Send className="h-3 w-3" />DEPT</Badge>,
        },
        { accessorKey: 'department', header: 'Department', cell: ({ getValue }) => <Badge variant="outline">{getValue()}</Badge> },
        { accessorKey: 'store', header: 'Store' },
        { accessorKey: 'lines', header: 'Lines' },
        {
            accessorKey: 'requested_qty', header: 'Qty',
            cell: ({ getValue }) => <span className="font-mono">{formatNumber(getValue())}</span>,
        },
        { accessorKey: 'needed_by', header: 'Needed', cell: ({ getValue }) => (getValue() ? formatDate(getValue()) : '—') },
        { accessorKey: 'created_by', header: 'Raised by' },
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
                        <Link href={url(`indents/${row.original.id}`)}>Open</Link>
                    </Button>
                </div>
            ),
        },
    ];

    return (
        <AppLayout
            title="Department indents"
            description="Departments ask stores for stock — the store approves (Z-4) and issues FEFO."
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Indents' }]}
        >
            <div className="mb-4 grid grid-cols-3 gap-4">
                <StatCard title="Total indents" value={indents.length} icon={ClipboardList} />
                <StatCard title="Awaiting my store" value={pendingStore} icon={Inbox} />
                <StatCard title="Part-issued (open)" value={indents.filter((i) => i.status === 'part_issued').length} icon={FilePlus2} />
            </div>

            <Section title="Indents" description="Draft → submitted → approved → issued. Closing accepts a shortfall; nothing edits stock without an issue."
                actions={can('B10.8.create') && (
                    <Button size="sm" asChild>
                        <Link href={url('indents/new')}><FilePlus2 className="h-4 w-4" /> New indent</Link>
                    </Button>
                )}>
                {indents.length === 0 ? (
                    <EmptyState icon={ClipboardList} title="No indents"
                        description="Departments you're a member of raise stock requests here." />
                ) : (
                    <DataTable columns={columns} data={indents} pageSize={15} searchPlaceholder="Filter…" />
                )}
            </Section>
        </AppLayout>
    );
}
