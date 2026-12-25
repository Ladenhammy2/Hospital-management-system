import { AlertTriangle, CalendarClock, PackageX, ShieldAlert, TriangleAlert } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { EmptyState } from '@/src/components/ui/feedback';
import { Button } from '@/src/components/ui/buttons';
import { ReportToolbar } from '@/src/components/reports';
import { formatCurrency, formatDate, formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { Link } from '@inertiajs/react';

const cell = (v) => <span className="text-xs">{v ?? '—'}</span>;
const num = (v) => <span className="text-xs">{formatNumber(v)}</span>;

/** B14.8 — Expiry & valuation: batches expired or nearing the `to`
 *  horizon, with the value at risk. `canCost` (B8.6.edit / I-8) decides
 *  whether unit_cost / value / supplier render — the service already
 *  null-masked them; the page just hides the columns. Write-offs live
 *  on the operational B8.7 expiry page — this report is read-only. */
export default function Expiry({ filters, report, canCost }) {
    const s = report.summary;

    const batchColumns = [
        { accessorKey: 'store', header: 'Store', cell: ({ getValue }) => cell(getValue()) },
        { accessorKey: 'drug', header: 'Drug', cell: ({ getValue }) => <span className="text-xs font-medium">{getValue()}</span> },
        { accessorKey: 'batch_no', header: 'Batch', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}</span> },
        { accessorKey: 'qty', header: 'Qty', cell: ({ getValue }) => num(getValue()) },
        { accessorKey: 'expires_at', header: 'Expires', cell: ({ getValue }) => <span className="text-xs">{formatDate(getValue())}</span> },
        { accessorKey: 'days_left', header: 'Days', cell: ({ getValue }) => getValue() < 0
            ? <Badge variant="destructive">{Math.abs(getValue())} ago</Badge>
            : getValue() <= 30 ? <Badge variant="warning">{getValue()}</Badge> : num(getValue()) },
        { accessorKey: 'quarantined', header: 'Quar.', cell: ({ getValue }) => getValue()
            ? <Badge variant="warning">Y</Badge> : cell('') },
        ...(canCost ? [
            { accessorKey: 'unit_cost', header: 'Unit cost', cell: ({ getValue }) => cell(getValue() === null ? '—' : formatCurrency(getValue())) },
            { accessorKey: 'value', header: 'Value', cell: ({ getValue }) => <span className="text-xs font-medium">{getValue() === null ? '—' : formatCurrency(getValue())}</span> },
            { accessorKey: 'supplier', header: 'Supplier', cell: ({ getValue }) => cell(getValue()) },
        ] : []),
    ];

    const bucketColumns = [
        { accessorKey: 'bucket', header: 'Bucket', cell: ({ getValue }) =>
            <Badge variant={getValue() === 'Expired' ? 'destructive' : getValue() === '≤30 days' ? 'warning' : 'secondary'}>{getValue()}</Badge> },
        { accessorKey: 'batches', header: 'Batches', cell: ({ getValue }) => num(getValue()) },
        { accessorKey: 'units', header: 'Units', cell: ({ getValue }) => num(getValue()) },
        ...(canCost ? [{ accessorKey: 'value', header: 'Value', cell: ({ getValue }) => cell(getValue() === null ? '—' : formatCurrency(getValue())) }] : []),
    ];

    const drugColumns = [
        { accessorKey: 'drug', header: 'Drug', cell: ({ getValue }) => <span className="text-xs font-medium">{getValue()}</span> },
        { accessorKey: 'batches', header: 'Batches', cell: ({ getValue }) => num(getValue()) },
        { accessorKey: 'units', header: 'Units', cell: ({ getValue }) => num(getValue()) },
        ...(canCost ? [{ accessorKey: 'value', header: 'Value', cell: ({ getValue }) => cell(getValue() === null ? '—' : formatCurrency(getValue())) }] : []),
    ];

    return (
        <AppLayout
            title="Expiry & valuation"
            description="B14.8 — batches expired or nearing the horizon, with the value at risk. Cost columns need the I-8 cost permission; write-offs are actioned on the expiry alerts page."
            breadcrumbs={[{ label: 'Reports', href: url('reports') }, { label: 'Expiry & valuation' }]}
        >
            <ReportToolbar
                route="reports/expiry"
                filters={filters}
                selects={[{ key: 'store_id', label: 'Store', options: report.stores, placeholder: 'All my stores' }]}
                export={{ cap: 'B14.8.export', url: 'reports/expiry-export' }}
            />

            <div className="mb-4 grid grid-cols-2 gap-4 lg:grid-cols-5">
                <StatCard title="Expired" value={formatNumber(s.expired)} icon={PackageX} />
                <StatCard title="Expiring ≤ horizon" value={formatNumber(s.expiring)} icon={CalendarClock} />
                <StatCard title="Units at risk" value={formatNumber(s.units_at_risk)} icon={AlertTriangle} />
                <StatCard title="Value at risk" value={s.value_at_risk === null ? '—' : formatCurrency(s.value_at_risk)} icon={TriangleAlert} />
                <StatCard title="Quarantined" value={formatNumber(s.quarantined)} icon={ShieldAlert} />
            </div>

            {!canCost && (
                <p className="mb-4 text-xs text-muted-foreground">
                    Cost, valuation, and supplier columns are hidden — they need the store cost permission (I-8).
                </p>
            )}

            <div className="mb-4 grid grid-cols-1 gap-4 lg:grid-cols-3">
                <Section title="Expiry buckets" description="On-hand units by how soon they expire.">
                    <DataTable columns={bucketColumns} data={report.matrix} pageSize={10}
                        empty={<EmptyState icon={PackageX} title="Nothing at risk" description="No expiring stock in your assigned stores." />} />
                </Section>
                <div className="lg:col-span-2">
                    <Section title="By drug" description="Top 20 drugs by value (or units) at risk.">
                        <DataTable columns={drugColumns} data={report.byDrug} pageSize={10}
                            empty={<EmptyState icon={PackageX} title="Nothing at risk" description="No expiring stock in your assigned stores." />} />
                    </Section>
                </div>
            </div>

            <Section
                title="Batch register"
                description="Every at-risk batch in your assigned stores (I-9), oldest expiry first."
                actions={(
                    <Link href={url('pharmacy/expiry')}>
                        <Button variant="outline" size="sm">Manage write-offs</Button>
                    </Link>
                )}
            >
                <DataTable columns={batchColumns} data={report.batches} pageSize={15}
                    empty={<EmptyState icon={PackageX} title="Nothing at risk" description="No expiring stock in your assigned stores." />} />
            </Section>
        </AppLayout>
    );
}
