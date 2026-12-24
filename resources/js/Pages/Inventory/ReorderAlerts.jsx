import { router, Link } from '@inertiajs/react';
import { useState } from 'react';
import { BellRing, FilePlus2, Inbox, TriangleAlert } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { EmptyState } from '@/src/components/ui/feedback';
import { Checkbox } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

/** B10.12 — reorder alerts: derived live (issuable ≤ reorder_level);
 *  nothing persists — a receipt drops the row off. Rows flagged
 *  in-flight (open PRQ/PO) can't be re-drafted; the action drafts ONE
 *  B10.1 requisition per store at suggested qty = level×2 − issuable. */
export default function ReorderAlerts({ alerts, stats }) {
    const { can } = usePermissions();
    const [picked, setPicked] = useState({}); // `${storeId}:${drugId}` → true

    const key = (a) => `${a.store_id}:${a.drug_id}`;
    const toggle = (a) => setPicked((p) => ({ ...p, [key(a)]: !p[key(a)] }));

    const byStore = alerts.reduce((acc, a) => {
        (acc[a.store_id] ??= { name: a.store, rows: [] }).rows.push(a);
        return acc;
    }, {});

    const draft = (storeId, rows) => {
        const ids = rows.filter((r) => picked[key(r)] && !r.in_flight).map((r) => r.drug_id);
        if (!ids.length) return;
        router.post(url('alerts/reorder/requisition'), { store_id: storeId, drug_ids: ids });
    };

    const columns = (storeId, rows) => [
        {
            id: 'pick', header: '',
            cell: ({ row }) => row.original.in_flight
                ? null
                : <Checkbox checked={!!picked[key(row.original)]}
                    onChange={() => toggle(row.original)} />,
        },
        {
            accessorKey: 'drug', header: 'Drug',
            cell: ({ row }) => (
                <span className="font-medium">
                    {row.original.drug}
                    {row.original.controlled && <Badge variant="destructive" className="ml-2 text-[10px]">C-8</Badge>}
                </span>
            ),
        },
        {
            accessorKey: 'severity', header: 'Severity',
            cell: ({ getValue }) => getValue() === 'critical'
                ? <Badge variant="destructive">CRITICAL</Badge>
                : <Badge variant="warning">LOW</Badge>,
        },
        {
            accessorKey: 'balance', header: 'Issuable',
            cell: ({ getValue }) => <span className="font-mono font-semibold text-red-700">{formatNumber(getValue())}</span>,
        },
        { accessorKey: 'reorder_level', header: 'Level', cell: ({ getValue }) => <span className="font-mono">{formatNumber(getValue())}</span> },
        {
            accessorKey: 'suggested_qty', header: 'Suggested order',
            cell: ({ getValue }) => <span className="font-mono">{formatNumber(getValue())}</span>,
        },
        {
            accessorKey: 'in_flight', header: 'In flight',
            cell: ({ getValue }) => getValue()
                ? <Link href={url(getValue().url.replace(/^\//, ''))} className="font-mono text-xs text-blue-700 hover:underline">{getValue().ref}</Link>
                : <span className="text-xs text-muted-foreground">—</span>,
        },
    ];

    return (
        <AppLayout
            title="Reorder alerts"
            description="Drugs at or below their reorder level in your stores — draft a requisition straight off the list."
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Reorder alerts' }]}
        >
            <div className="mb-4 grid grid-cols-3 gap-4">
                <StatCard title="Critical (stocked out)" value={stats.critical} icon={TriangleAlert} />
                <StatCard title="Low" value={stats.low} icon={BellRing} />
                <StatCard title="Already in flight" value={stats.covered} icon={Inbox} />
            </div>

            {alerts.length === 0 ? (
                <Section title="All clear">
                    <EmptyState icon={BellRing} title="Nothing below reorder level"
                        description="Set reorder_level on drugs (masters) — rows appear here the moment stock dips." />
                </Section>
            ) : (
                Object.entries(byStore).map(([storeId, group]) => (
                    <Section key={storeId} title={group.name} className="mt-4"
                        description={`${group.rows.length} drug(s) at or below reorder level`}
                        actions={can('B10.1.create') && (
                            <Button size="sm" onClick={() => draft(storeId, group.rows)}
                                disabled={!group.rows.some((r) => picked[key(r)] && !r.in_flight)}>
                                <FilePlus2 className="h-4 w-4" /> Draft requisition
                            </Button>
                        )}>
                        <DataTable columns={columns(storeId, group.rows)} data={group.rows} pageSize={15}
                            searchPlaceholder="Filter…" />
                    </Section>
                ))
            )}
        </AppLayout>
    );
}
