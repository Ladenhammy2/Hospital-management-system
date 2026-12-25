import { router, Link } from '@inertiajs/react';
import { AlertTriangle, ArrowDownToLine, Boxes, PackageX, Scale, Skull, TriangleAlert } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Alert, EmptyState } from '@/src/components/ui/feedback';
import { Button } from '@/src/components/ui/buttons';
import { DatePicker } from '@/src/components/ui/inputs';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatCurrency, formatDate, formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const cell = (v) => <span className="text-xs">{v ?? '—'}</span>;
const num = (v) => <span className="text-xs">{formatNumber(v)}</span>;
const money = (v) => <span className="text-xs">{v === null || v === undefined ? '—' : formatCurrency(v)}</span>;

const clean = (params) =>
    Object.fromEntries(Object.entries(params).filter(([, v]) => v !== undefined && v !== null && v !== ''));

/** B14.7 — Stock valuation: a SNAPSHOT at `as_of`, not a window — the
 *  ledger reconstructs on-hand at that date. Filter bar mirrors
 *  ReportToolbar's layout but swaps the range picker for a single
 *  date. `canCost` (B8.6.edit / I-8) decides whether cost / sale /
 *  margin render — the service already null-masked them. */
export default function StockValuation({ filters, report, canCost }) {
    const { can } = usePermissions();
    const s = report.summary;

    const apply = (patch) =>
        router.get(url('reports/stock-valuation'), clean({ ...filters, ...patch }), { preserveState: true });
    const exportHref = `${url('reports/stock-valuation-export')}?${new URLSearchParams(clean(filters)).toString()}`;

    const storeColumns = [
        { accessorKey: 'store', header: 'Store', cell: ({ getValue }) => <span className="text-xs font-medium">{getValue()}</span> },
        { accessorKey: 'skus', header: 'SKUs', cell: ({ getValue }) => num(getValue()) },
        { accessorKey: 'batches', header: 'Batches', cell: ({ getValue }) => num(getValue()) },
        { accessorKey: 'units', header: 'Units', cell: ({ getValue }) => num(getValue()) },
        ...(canCost ? [
            { accessorKey: 'cost_value', header: 'Cost value', cell: ({ getValue }) => money(getValue()) },
            { accessorKey: 'sale_value', header: 'Sale value', cell: ({ getValue }) => money(getValue()) },
            { accessorKey: 'margin', header: 'Margin', cell: ({ getValue }) => money(getValue()) },
        ] : []),
    ];

    const lineColumns = [
        { accessorKey: 'store', header: 'Store', cell: ({ getValue }) => cell(getValue()) },
        { accessorKey: 'drug', header: 'Drug', cell: ({ getValue }) => <span className="text-xs font-medium">{getValue()}</span> },
        { accessorKey: 'code', header: 'Code', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue() ?? '—'}</span> },
        { accessorKey: 'batches', header: 'Batches', cell: ({ getValue }) => num(getValue()) },
        { accessorKey: 'qty', header: 'Qty', cell: ({ getValue }) => getValue() < 0
            ? <Badge variant="destructive">{formatNumber(getValue())}</Badge> : num(getValue()) },
        ...(canCost ? [
            { accessorKey: 'avg_unit_cost', header: 'Avg cost', cell: ({ getValue }) => money(getValue()) },
            { accessorKey: 'cost_value', header: 'Cost value', cell: ({ getValue }) => money(getValue()) },
            { accessorKey: 'sale_price', header: 'Sale price', cell: ({ getValue }) => money(getValue()) },
            { accessorKey: 'sale_value', header: 'Sale value', cell: ({ getValue }) => <span className="text-xs font-medium">{getValue() === null ? '—' : formatCurrency(getValue())}</span> },
            { accessorKey: 'margin', header: 'Margin', cell: ({ getValue }) => money(getValue()) },
        ] : []),
        { accessorKey: 'expiring_90', header: 'Exp ≤90d', cell: ({ getValue }) => getValue() > 0
            ? <Badge variant="warning">{formatNumber(getValue())}</Badge> : cell('') },
        { accessorKey: 'last_movement_at', header: 'Last move', cell: ({ getValue }) => <span className="text-xs">{getValue() ? formatDate(getValue()) : '—'}</span> },
        { accessorKey: 'id', header: 'Flags', cell: ({ row }) => (
            <span className="flex gap-1">
                {row.original.below_reorder && <Badge variant="warning">Reorder</Badge>}
                {row.original.dead_stock && <Badge variant="secondary">Dead</Badge>}
                {row.original.controlled && <Badge variant="outline">CD</Badge>}
                {row.original.unpriced_batches > 0 && <Badge variant="destructive">No cost</Badge>}
            </span>
        ) },
    ];

    const anomalyColumns = [
        { accessorKey: 'store', header: 'Store', cell: ({ getValue }) => cell(getValue()) },
        { accessorKey: 'drug', header: 'Drug', cell: ({ getValue }) => <span className="text-xs font-medium">{getValue()}</span> },
        { accessorKey: 'qty', header: 'Qty', cell: ({ getValue }) => getValue() < 0
            ? <Badge variant="destructive">{formatNumber(getValue())}</Badge> : num(getValue()) },
        { accessorKey: 'negative', header: 'Issue', cell: ({ row }) => (
            <span className="flex gap-1">
                {row.original.negative && <Badge variant="destructive">Negative on-hand</Badge>}
                {row.original.unpriced_batches > 0 && <Badge variant="warning">{row.original.unpriced_batches} unpriced batch{row.original.unpriced_batches > 1 ? 'es' : ''}</Badge>}
            </span>
        ) },
    ];

    return (
        <AppLayout
            title="Stock valuation"
            description={`B14.7 — on-hand quantities and value at cost and sale price, as of ${formatDate(report.as_of)}. The ledger reconstructs stock at any past date.`}
            breadcrumbs={[{ label: 'Reports', href: url('reports') }, { label: 'Stock valuation' }]}
        >
            {/* Same layout as ReportToolbar, but a single as-of date —
                valuation is a snapshot, not a window. */}
            <div className="mb-4 flex flex-wrap items-end justify-between gap-3">
                <div className="flex flex-wrap items-end gap-2">
                    <div>
                        <label className="mb-1 block text-xs font-medium text-muted-foreground">As of</label>
                        <DatePicker
                            value={filters.as_of}
                            max={new Date().toISOString().slice(0, 10)}
                            onChange={(v) => apply({ as_of: v || undefined })}
                        />
                    </div>
                    <div>
                        <label className="mb-1 block text-xs font-medium text-muted-foreground">Store</label>
                        <SearchableSelect
                            value={filters.store_id ? String(filters.store_id) : ''}
                            onChange={(v) => apply({ store_id: v || undefined })}
                            options={report.stores}
                            placeholder="All my stores"
                            className="w-52"
                        />
                    </div>
                </div>
                {can('B14.7.export') && (
                    <Button size="sm" variant="outline" asChild>
                        <a href={exportHref}>
                            <ArrowDownToLine className="h-4 w-4" /> Export CSV
                        </a>
                    </Button>
                )}
            </div>

            <div className="mb-4 grid grid-cols-2 gap-4 lg:grid-cols-6">
                <StatCard title="SKUs on hand" value={formatNumber(s.skus)} icon={Boxes} />
                <StatCard title="Units" value={formatNumber(s.units)} icon={Scale} />
                <StatCard title="Cost value" value={s.cost_value === null ? '—' : formatCurrency(s.cost_value)} icon={Boxes} />
                <StatCard title="Sale value" value={s.sale_value === null ? '—' : formatCurrency(s.sale_value)} icon={Boxes} />
                <StatCard title="Margin" value={s.margin === null ? '—' : `${formatCurrency(s.margin)}${s.margin_pct !== null ? ` (${s.margin_pct}%)` : ''}`} icon={TriangleAlert} />
                <StatCard title="Below reorder" value={formatNumber(s.below_reorder)} icon={AlertTriangle} />
            </div>

            {!canCost && (
                <p className="mb-4 text-xs text-muted-foreground">
                    Cost, sale, and margin columns are hidden — they need the store cost permission (I-8).
                </p>
            )}

            {(s.negative_lines > 0 || s.unpriced_batches > 0 || s.dead_stock > 0) && (
                <Alert variant="warning" className="mb-4">
                    {s.negative_lines > 0 && `${s.negative_lines} line${s.negative_lines > 1 ? 's' : ''} with negative on-hand (ledger anomaly). `}
                    {s.unpriced_batches > 0 && `${s.unpriced_batches} batch${s.unpriced_batches > 1 ? 'es' : ''} carry no unit cost — their value is excluded. `}
                    {s.dead_stock > 0 && `${s.dead_stock} line${s.dead_stock > 1 ? 's' : ''} with no movement in 90+ days.`}
                </Alert>
            )}

            <div className="mb-4 grid grid-cols-1 gap-4 lg:grid-cols-3">
                <Section title="By store" description="Value on hand per assigned store (I-9).">
                    <DataTable columns={storeColumns} data={report.byStore} pageSize={10}
                        empty={<EmptyState icon={Boxes} title="No stock" description="Nothing on hand in your assigned stores." />} />
                </Section>
                <div className="lg:col-span-2">
                    <Section title="Anomalies" description="Negative balances and unpriced batches — the data-quality signal a valuation exists to catch."
                        actions={report.anomalies.length === 0 ? undefined : (
                            <Link href={url('reports/expiry')}>
                                <Button variant="outline" size="sm">Expiry report</Button>
                            </Link>
                        )}>
                        <DataTable columns={anomalyColumns} data={report.anomalies} pageSize={10}
                            empty={<EmptyState icon={Skull} title="Clean ledger" description="No negative balances or unpriced batches." />} />
                    </Section>
                </div>
            </div>

            <Section
                title="Drug × store register"
                description="Every non-zero on-hand line at the as-of date, highest cost value first."
                actions={(
                    <Link href={url('reports/consumption')}>
                        <Button variant="outline" size="sm">Consumption report</Button>
                    </Link>
                )}
            >
                <DataTable columns={lineColumns} data={report.lines} pageSize={15}
                    empty={<EmptyState icon={PackageX} title="No stock" description="Nothing on hand in your assigned stores." />} />
            </Section>
        </AppLayout>
    );
}
