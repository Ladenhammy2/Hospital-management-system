import { Link } from '@inertiajs/react';
import { ArrowLeft, Boxes, Repeat, Warehouse } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

/** A8.3 — one drug's stock ledger: every movement across the branch's
 *  stores, newest first, with a running balance and I-7 provenance
 *  links back to the posting document. Read-only — stock changes only
 *  ever happen through movement pages (I-1). */
export default function DrugMovements({ drug, store, balanceStore, balanceBranch, movements }) {
    const columns = [
        { accessorKey: 'at', header: 'At', cell: ({ getValue }) => <span className="text-xs text-muted-foreground">{getValue()}</span> },
        {
            accessorKey: 'type', header: 'Type',
            cell: ({ getValue }) => (
                <Badge variant={{
                    receipt: 'success', dispense: 'warning', issue: 'warning', return_in: 'success',
                    transfer_in: 'info', transfer_out: 'secondary',
                    return_writeoff: 'destructive', expiry_writeoff: 'destructive', adjustment: 'outline',
                }[getValue()] ?? 'outline'}>
                    {getValue().replace('_', ' ').toUpperCase()}
                </Badge>
            ),
        },
        {
            accessorKey: 'quantity', header: 'Qty',
            cell: ({ row }) => (
                <span className={cn('font-mono text-sm font-medium',
                    row.original.quantity > 0 ? 'text-emerald-700' : 'text-red-700')}>
                    {row.original.quantity > 0 ? '+' : ''}{formatNumber(row.original.quantity)}
                </span>
            ),
        },
        {
            accessorKey: 'after', header: 'Balance',
            cell: ({ getValue }) => <span className="font-mono text-sm">{formatNumber(getValue())}</span>,
        },
        { accessorKey: 'batch', header: 'Batch', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue() ?? '—'}</span> },
        { accessorKey: 'store', header: 'Store', cell: ({ getValue }) => <span className="text-xs">{getValue() ?? '—'}</span> },
        { accessorKey: 'reason', header: 'Reason', cell: ({ getValue }) => <span className="block max-w-[220px] truncate text-xs text-muted-foreground">{getValue() ?? '—'}</span> },
        {
            accessorKey: 'source',
            header: 'Source',
            cell: ({ getValue }) => {
                const s = getValue();
                if (!s) return <span className="text-xs text-muted-foreground">—</span>;
                return s.url
                    ? <Link href={url(s.url)} className="font-mono text-xs text-blue-700 hover:underline">{s.label}</Link>
                    : <span className="font-mono text-xs text-muted-foreground">{s.label}</span>;
            },
        },
        { accessorKey: 'by', header: 'By', cell: ({ getValue }) => <span className="text-xs">{getValue()}</span> },
    ];

    return (
        <AppLayout
            title={`${drug.label} — stock movements`}
            description="The full branch ledger for this drug — the running balance is derived from the movements themselves (I-1)."
            breadcrumbs={[
                { label: 'Masters' },
                { label: 'Drug / Medicine Catalogue', href: route('masters.drugs') },
                { label: 'Stock movements' },
            ]}
            actions={
                <Button variant="outline" asChild>
                    <Link href={route('masters.drugs')}><ArrowLeft className="h-4 w-4" /> Back to catalogue</Link>
                </Button>
            }
        >
            <div className="mb-4 grid grid-cols-2 gap-4 md:grid-cols-3">
                <StatCard title={store ? `Balance — ${store.name}` : 'Balance — my store (no assignment)'}
                    value={balanceStore === null ? '—' : formatNumber(balanceStore)}
                    icon={Boxes} />
                <StatCard title="Balance — all stores (branch)" value={formatNumber(balanceBranch)} icon={Warehouse} />
                <StatCard title="Movements logged" value={movements.length} icon={Repeat} />
            </div>

            <Section title={`Movement ledger (${movements.length})`}
                description="Newest first — the Balance column is the on-hand figure after that movement posted.">
                {movements.length === 0 ? (
                    <p className="text-sm text-muted-foreground">No movements recorded for this drug yet.</p>
                ) : (
                    <DataTable columns={columns} data={movements} pageSize={15} />
                )}
            </Section>
        </AppLayout>
    );
}
