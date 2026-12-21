import { Link, router } from '@inertiajs/react';
import { ArrowDownToLine, Building2, Clock3, FileWarning, UserRound } from 'lucide-react';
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
import { formatDate } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const bucketVariant = { '0-30': 'outline', '31-60': 'warning', '61-90': 'warning', '90+': 'destructive' };

/** B9.10 — outstanding / debtors: open invoice balances aged by the
 *  raised date (0-30/31-60/61-90/90+). Patient vs sponsor split; CSV
 *  under B9.10.export. */
export default function Debtors({ filters, rows, stats }) {
    const { can } = usePermissions();

    const pickRange = ({ from, to }) => router.get(url('billing/reports/debtors'),
        { from: from || undefined, to: to || undefined }, { preserveState: true });

    const columns = [
        {
            accessorKey: 'number', header: 'Invoice',
            cell: ({ row }) => (
                <Link href={url(`billing/invoices/${row.original.id}`)}
                    className="font-mono text-xs font-semibold text-primary hover:underline">
                    {row.original.number}
                </Link>
            ),
        },
        {
            accessorKey: 'patient', header: 'Patient',
            cell: ({ row }) => (
                <div>
                    <div className="font-medium">{row.original.patient}</div>
                    {row.original.mrn && <div className="text-xs text-muted-foreground font-mono">{row.original.mrn}</div>}
                </div>
            ),
        },
        {
            accessorKey: 'payer', header: 'Payer',
            cell: ({ row }) => row.original.payer === 'sponsor'
                ? <Badge variant="info">{row.original.sponsor ?? 'sponsor'}</Badge>
                : <Badge variant="outline">patient</Badge>,
        },
        { accessorKey: 'raised_at', header: 'Raised', cell: ({ getValue }) => <span className="text-xs">{formatDate(getValue())}</span> },
        {
            accessorKey: 'bucket', header: 'Age',
            cell: ({ row }) => (
                <Badge variant={bucketVariant[row.original.bucket] ?? 'outline'}>
                    {row.original.bucket}d · {row.original.age_days}d old
                </Badge>
            ),
        },
        { accessorKey: 'total', header: 'Billed', cell: ({ getValue }) => <MoneyDisplay amount={getValue()} /> },
        { accessorKey: 'paid', header: 'Paid', cell: ({ getValue }) => <MoneyDisplay amount={getValue()} /> },
        {
            accessorKey: 'due', header: 'Outstanding',
            cell: ({ row }) => (
                <span className={cn('font-medium', row.original.bucket === '90+' && 'text-red-700')}>
                    <MoneyDisplay amount={row.original.due} />
                </span>
            ),
        },
    ];

    return (
        <AppLayout
            title="Outstanding & debtors"
            description="B9.10 — open balances aged by the raised date; sponsor rows claim through B9.4."
            breadcrumbs={[{ label: 'Billing' }, { label: 'Debtors' }]}
        >
            <div className="mb-4 flex flex-wrap items-end justify-between gap-3">
                <div>
                    <label className="mb-1 block text-xs font-medium text-muted-foreground">Raised between</label>
                    <DateRangePicker
                        value={{ from: filters.from, to: filters.to }}
                        onChange={pickRange}
                    />
                </div>
                {can('B9.10.export') && (
                    <Button size="sm" variant="outline" asChild>
                        <a href={url(`billing/reports/debtors-export?from=${filters.from ?? ''}&to=${filters.to ?? ''}`)}>
                            <ArrowDownToLine className="h-4 w-4" /> Export CSV
                        </a>
                    </Button>
                )}
            </div>

            <div className="mb-4 grid grid-cols-2 gap-4 lg:grid-cols-4">
                <StatCard title="Open invoices" value={stats.invoices} icon={FileWarning} />
                <StatCard title="Total outstanding" value={<MoneyDisplay amount={stats.outstanding} />} icon={Clock3} />
                <StatCard title="Patient-owed" value={<MoneyDisplay amount={stats.patient} />} icon={UserRound} />
                <StatCard title="Sponsor A/R" value={<MoneyDisplay amount={stats.sponsor} />} icon={Building2} />
            </div>

            <div className="mb-4 grid grid-cols-2 gap-4 lg:grid-cols-4">
                {Object.entries(stats.buckets).map(([b, v]) => (
                    <div key={b} className="rounded-lg border p-3">
                        <div className="text-xs text-muted-foreground">{b} days</div>
                        <div className="mt-1 text-lg font-semibold"><MoneyDisplay amount={v.due} /></div>
                        <div className="text-xs text-muted-foreground">{v.count} invoice{v.count === 1 ? '' : 's'}</div>
                    </div>
                ))}
            </div>

            <Section title="Open balances" description="Every invoice still owing — collection happens at the cashier desk; sponsor rows claim.">
                <DataTable columns={columns} data={rows} pageSize={15}
                    searchPlaceholder="Filter…"
                    empty={<EmptyState icon={FileWarning} title="Nothing outstanding" description="Every raised bill is settled — no debtors as of this date." />} />
            </Section>
        </AppLayout>
    );
}
