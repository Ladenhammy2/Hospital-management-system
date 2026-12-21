import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { FileText, HandCoins, Plus, ReceiptText } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { DateRangePicker } from '@/src/components/ui/inputs';
import { EmptyState } from '@/src/components/ui/feedback';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const statusVariant = { unpaid: 'warning', part_paid: 'info', paid: 'success', cancelled: 'destructive' };
const claimVariant = { draft: 'secondary', submitted: 'info', paid: 'success', denied: 'destructive' };

/** B9.1 — the billing-domain invoice record: every invoice regardless
 *  of origin (manual bill, visit auto-charge, dispensation). Collection
 *  itself is the cashier desk (B9.3) — this surface owns the document:
 *  lines, payer, discounts, claim, deposits. */
export default function InvoicesIndex({ rows, filters, stats }) {
    const { can } = usePermissions();
    const [q, setQ] = useState(filters.q || '');
    const [status, setStatus] = useState(filters.status || 'all');
    const [payer, setPayer] = useState(filters.payer || 'all');
    const scoped = filters.scope === 'op';

    const apply = (over = {}) => router.get(url('billing/invoices'), {
        q: over.q ?? q, status: over.status ?? status, payer: over.payer ?? payer,
        scope: scoped ? 'op' : undefined,
        // 'from' present in over = an explicit change (clearing included).
        from: 'from' in over ? (over.from || undefined) : (filters.from || undefined),
        to: 'to' in over ? (over.to || undefined) : (filters.to || undefined),
    }, { preserveState: true, preserveScroll: true });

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
            accessorKey: 'payer', header: 'Payer',
            cell: ({ row }) => row.original.payer === 'sponsor'
                ? <Badge variant="info" title={row.original.sponsor}>sponsor{row.original.sponsor ? ` — ${row.original.sponsor}` : ''}</Badge>
                : <Badge variant="outline">patient</Badge>,
        },
        {
            accessorKey: 'claim', header: 'Claim',
            cell: ({ getValue }) => getValue()
                ? <Badge variant={claimVariant[getValue()] ?? 'outline'}>{getValue()}</Badge>
                : <span className="text-xs text-muted-foreground">—</span>,
        },
        { accessorKey: 'raised_at', header: 'Raised', cell: ({ getValue }) => <span className="text-sm">{formatDateTime(getValue())}</span> },
        { accessorKey: 'total', header: 'Total', cell: ({ getValue }) => <MoneyDisplay amount={getValue()} /> },
        {
            accessorKey: 'due', header: 'Due',
            cell: ({ row }) => row.original.due > 0
                ? <span className="font-medium text-amber-700"><MoneyDisplay amount={row.original.due} /></span>
                : <MoneyDisplay amount={row.original.due} />,
        },
        {
            accessorKey: 'status', header: 'Status',
            cell: ({ getValue }) => <Badge variant={statusVariant[getValue()] ?? 'outline'}>{getValue().replace('_', ' ')}</Badge>,
        },
    ];

    return (
        <AppLayout
            title={scoped ? 'Billing — OP invoices' : 'Billing — receipts'}
            description={scoped
                ? 'Outpatient invoices — bills on registered patients (visits, labs, imaging, pharmacy). Counter sales to unregistered buyers live on the Receipts register.'
                : 'Every bill in one ledger — manual bills, visit auto-charges, dispensations. Collection happens at the cashier desk (B9.3).'}
            breadcrumbs={[{ label: 'Billing' }, { label: scoped ? 'OP Invoices' : 'Receipts' }]}
        >
            <div className="mb-4 grid grid-cols-2 gap-4 lg:grid-cols-4">
                <StatCard title="Open bills" value={stats.open} icon={FileText} />
                <StatCard title="Patient outstanding" value={<MoneyDisplay amount={stats.outstanding} />} icon={ReceiptText} />
                <StatCard title="Sponsor A/R" value={<MoneyDisplay amount={stats.sponsor_ar} />} icon={HandCoins} />
                <StatCard title="Raised today" value={<MoneyDisplay amount={stats.raised_today} />} icon={FileText} />
            </div>

            <div className="mb-3 flex flex-wrap items-center gap-2">
                {['all', 'unpaid', 'part_paid', 'paid', 'cancelled'].map((s) => (
                    <Button key={s} size="sm" variant={status === s ? 'default' : 'outline'}
                        onClick={() => { setStatus(s); apply({ status: s }); }}>
                        {s.replace('_', ' ')}
                    </Button>
                ))}
                <span className="mx-1 h-4 w-px bg-border" />
                {['all', 'patient', 'sponsor'].map((p) => (
                    <Button key={p} size="sm" variant={payer === p ? 'secondary' : 'outline'}
                        onClick={() => { setPayer(p); apply({ payer: p }); }}>
                        {p}
                    </Button>
                ))}
                <div className="ml-auto flex items-center gap-2">
                    <DateRangePicker className="w-72" value={{ from: filters.from ?? '', to: filters.to ?? '' }}
                        onChange={(r) => apply({ from: r.from, to: r.to })} />
                    <input value={q} onChange={(e) => setQ(e.target.value)}
                        onKeyDown={(e) => e.key === 'Enter' && apply()}
                        placeholder="Invoice # / MRN / name…"
                        className="h-9 w-56 rounded-md border border-input bg-white px-3 text-sm shadow-sm" />
                    <Button size="sm" variant="outline" onClick={() => apply()}>Search</Button>
                    {can('B9.1.create') && (
                        <Button size="sm" asChild>
                            <Link href={url('billing/invoices/create')}><Plus className="h-4 w-4" /> New bill</Link>
                        </Button>
                    )}
                </div>
            </div>

            <Section title="Invoices" description="F-1 ledger — cancelled rows are marked, never deleted.">
                <DataTable columns={columns} data={rows} pageSize={15}
                    searchPlaceholder="Filter…"
                    empty={<EmptyState icon={FileText} title="No invoices" description="Raise a manual bill or let a visit auto-charge land here." />} />
            </Section>
        </AppLayout>
    );
}
