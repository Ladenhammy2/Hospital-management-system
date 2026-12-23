import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { FileText, Send, ShieldCheck } from 'lucide-react';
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

const statusVariant = {
    draft: 'secondary', submitted: 'info', queried: 'warning',
    resubmitted: 'info', part_paid: 'warning', paid: 'success',
    rejected: 'destructive', cancelled: 'outline',
};

/** B9.4 — claim preparation: CLM- shells over sponsor-billed invoices
 *  (B9.5). draft → submitted here; B11 owns tracking/remittance. */
export default function ClaimsIndex({ rows, filters, stats }) {
    const { can } = usePermissions();
    const [q, setQ] = useState(filters.q || '');
    const [status, setStatus] = useState(filters.status || 'all');

    const apply = (over = {}) => router.get(url('billing/claims'), {
        q: over.q ?? q, status: over.status ?? status,
        from: 'from' in over ? (over.from || undefined) : (filters?.from || undefined),
        to: 'to' in over ? (over.to || undefined) : (filters?.to || undefined),
    }, { preserveState: true, preserveScroll: true });

    const submit = (id) => router.post(url(`billing/claims/${id}/submit`), {}, { preserveScroll: true });

    const columns = [
        {
            accessorKey: 'number', header: 'Claim',
            cell: ({ row }) => can('B11.3.view') ? (
                <Link href={url(`billing/claims/${row.original.id}`)}
                    className="font-mono text-xs font-semibold text-primary hover:underline">
                    {row.original.number}
                </Link>
            ) : <span className="font-mono text-xs font-semibold">{row.original.number}</span>,
        },
        {
            accessorKey: 'invoices', header: 'Invoices',
            cell: ({ row }) => (
                <div className="flex flex-wrap gap-x-2 gap-y-0.5">
                    {row.original.invoices.map((inv) => (
                        <Link key={inv.id} href={url(`billing/invoices/${inv.id}`)}
                            className="font-mono text-xs text-primary hover:underline">
                            {inv.number}
                        </Link>
                    ))}
                </div>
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
        { accessorKey: 'sponsor', header: 'Sponsor', cell: ({ getValue }) => <Badge variant="info">{getValue()}</Badge> },
        {
            accessorKey: 'amount', header: 'Claim amount',
            cell: ({ row }) => (
                <div>
                    <MoneyDisplay amount={row.original.amount} />
                    <div className="text-xs text-muted-foreground">of <MoneyDisplay amount={row.original.invoice_total} /> billed across {row.original.invoices.length} bill{row.original.invoices.length === 1 ? '' : 's'}</div>
                </div>
            ),
        },
        {
            accessorKey: 'status', header: 'Status',
            cell: ({ getValue }) => <Badge variant={statusVariant[getValue()] ?? 'outline'}>{getValue()}</Badge>,
        },
        { accessorKey: 'prepared_by', header: 'Prepared by', cell: ({ getValue }) => <span className="text-xs">{getValue()}</span> },
        {
            accessorKey: 'submitted_at', header: 'Submitted',
            cell: ({ row }) => row.original.submitted_at
                ? <span className="text-xs">{formatDateTime(row.original.submitted_at)} by {row.original.submitted_by}</span>
                : <span className="text-xs text-muted-foreground">—</span>,
        },
        {
            id: 'actions', header: '',
            cell: ({ row }) => can('B9.4.edit') && row.original.status === 'draft' && (
                <div className="flex justify-end">
                    <Button size="sm" variant="outline" onClick={() => submit(row.original.id)}>
                        <Send className="h-4 w-4" /> Submit
                    </Button>
                </div>
            ),
        },
    ];

    return (
        <AppLayout
            title="Insurance claims"
            description="B9.4 — claims prepared from sponsor-billed invoices. B11 takes over after submit (tracking, remittance, resubmission)."
            breadcrumbs={[{ label: 'Billing' }, { label: 'Claims' }]}
        >
            <div className="mb-4 grid grid-cols-3 gap-4">
                <StatCard title="Drafts" value={stats.drafts} icon={FileText} />
                <StatCard title="Submitted" value={stats.submitted} icon={Send} />
                <StatCard title="Submitted value" value={<MoneyDisplay amount={stats.submitted_value} />} icon={ShieldCheck} />
            </div>

            <div className="mb-3 flex flex-wrap items-center gap-2">
                {['all', 'draft', 'submitted', 'queried', 'resubmitted', 'part_paid', 'paid', 'rejected', 'cancelled'].map((s) => (
                    <Button key={s} size="sm" variant={status === s ? 'default' : 'outline'}
                        onClick={() => { setStatus(s); apply({ status: s }); }}>
                        {s}
                    </Button>
                ))}
                <div className="ml-auto flex items-center gap-2">
                    <DateRangePicker className="w-72" value={{ from: filters?.from ?? '', to: filters?.to ?? '' }}
                        onChange={(r) => apply({ from: r.from, to: r.to })} />
                    <input value={q} onChange={(e) => setQ(e.target.value)}
                        onKeyDown={(e) => e.key === 'Enter' && apply()}
                        placeholder="Claim # / sponsor / invoice…"
                        className="h-9 w-56 rounded-md border border-input bg-white px-3 text-sm shadow-sm" />
                    <Button size="sm" variant="outline" onClick={() => apply()}>Search</Button>
                </div>
            </div>

            <Section title="Claims" description="Prepare a claim from a sponsor-billed invoice's document page.">
                <DataTable columns={columns} data={rows} pageSize={15}
                    searchPlaceholder="Filter…"
                    empty={<EmptyState icon={ShieldCheck} title="No claims" description="Assign a bill to a sponsor (B9.5), then prepare its claim from the invoice page." />} />
            </Section>
        </AppLayout>
    );
}
