import { Link, router } from '@inertiajs/react';
import { Building2, FileText, Send } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { Alert, EmptyState } from '@/src/components/ui/feedback';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDate, formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const statusVariant = { unpaid: 'warning', part_paid: 'info', paid: 'success', cancelled: 'destructive' };
const claimVariant = {
    draft: 'secondary', submitted: 'info', queried: 'warning',
    resubmitted: 'info', part_paid: 'warning', paid: 'success',
    rejected: 'destructive', cancelled: 'outline',
};

/** B9.12 — one coverage's consolidated corporate statement: every
 *  bill papered to it, the claims those bills ride on, and the
 *  one-paper claim actions. */
export default function LaterBillingGroup({ patient, coverage, invoices, claims, unclaimed, preauth }) {
    const { can } = usePermissions();

    const billed = invoices.reduce((s, i) => s + (i.status !== 'cancelled' ? i.total : 0), 0);
    const due = invoices.reduce((s, i) => s + i.due, 0);

    const prepareClaim = () => router.post(
        url(`billing/later-billing/${coverage.id}/claim`), {}, { preserveScroll: true });
    const submitClaim = (id) => router.post(
        url(`billing/claims/${id}/submit`), {}, { preserveScroll: true });

    const invoiceCols = [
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
            accessorKey: 'source', header: 'Source',
            cell: ({ getValue }) => <Badge variant="outline" className="capitalize">{getValue()}</Badge>,
        },
        {
            accessorKey: 'raised_at', header: 'Raised',
            cell: ({ getValue }) => <span className="text-sm">{formatDateTime(getValue())}</span>,
        },
        { accessorKey: 'total', header: 'Total', cell: ({ getValue }) => <MoneyDisplay amount={getValue()} /> },
        {
            accessorKey: 'due', header: 'Due',
            cell: ({ getValue }) => (
                <MoneyDisplay amount={getValue()}
                    className={getValue() > 0 ? 'font-semibold text-amber-700' : 'text-emerald-700'} />
            ),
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
            accessorKey: 'claim', header: 'Claim',
            cell: ({ getValue }) => getValue()
                ? (can('B11.3.view')
                    ? <Link href={url(`billing/claims/${getValue().id}`)}
                        className="font-mono text-xs text-primary hover:underline">{getValue().number}</Link>
                    : <span className="font-mono text-xs">{getValue().number}</span>)
                : <span className="text-xs text-muted-foreground">—</span>,
        },
    ];

    const claimCols = [
        {
            accessorKey: 'number', header: 'Claim',
            cell: ({ row }) => can('B11.3.view') ? (
                <Link href={url(`billing/claims/${row.original.id}`)}
                    className="font-mono text-xs font-semibold text-primary hover:underline">
                    {row.original.number}
                </Link>
            ) : <span className="font-mono text-xs font-semibold">{row.original.number}</span>,
        },
        { accessorKey: 'amount', header: 'Amount', cell: ({ getValue }) => <MoneyDisplay amount={getValue()} /> },
        {
            accessorKey: 'status', header: 'Status',
            cell: ({ getValue }) => <Badge variant={claimVariant[getValue()] ?? 'outline'}>{getValue()}</Badge>,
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
            cell: ({ row }) => row.original.status === 'draft' && can('B9.4.edit') && (
                <div className="flex justify-end">
                    <Button size="sm" variant="outline" onClick={() => submitClaim(row.original.id)}>
                        <Send className="h-4 w-4" /> Submit
                    </Button>
                </div>
            ),
        },
    ];

    return (
        <AppLayout
            title={`Later billing — ${patient?.name ?? 'Patient'}`}
            description={`Corporate statement for ${coverage.sponsor ?? 'sponsor'} coverage ${coverage.member_no ?? ''} — bills settle as one claim paper.`}
            breadcrumbs={[
                { label: 'Billing' },
                { label: 'Later Billing', href: url('billing/later-billing') },
                { label: patient?.mrn ?? 'Coverage' },
            ]}
        >
            <div className="mb-4 grid grid-cols-4 gap-4">
                <StatCard title="Bills" value={invoices.length} icon={FileText} />
                <StatCard title="Billed" value={<MoneyDisplay amount={billed} />} icon={Building2} />
                <StatCard title="Due to sponsor" value={<MoneyDisplay amount={due} />} icon={Building2} />
                <StatCard title="Awaiting claim" value={unclaimed} icon={Send} />
            </div>

            {/* B11.1 — armed sponsor: show the covering pre-auth before preparing a claim */}
            {preauth?.required && (
                <Alert className="mb-4"
                    variant={preauth.number ? 'info' : 'warning'}
                    title={preauth.number ? `Pre-auth ${preauth.number} covers this coverage` : 'Pre-authorization required'}>
                    {preauth.number
                        ? <>Headroom left: <MoneyDisplay amount={preauth.remaining} />{preauth.valid_to ? ` · valid until ${formatDate(preauth.valid_to)}` : ''}</>
                        : 'This sponsor requires pre-authorization and no approved pre-auth covers the outstanding amount — claim submission will be refused (B11.1).'}
                </Alert>
            )}

            <Section title={`${coverage.sponsor} — ${patient?.name}`}
                description={`Member ${coverage.member_no ?? '—'}${coverage.policy_no ? ` · Policy ${coverage.policy_no}` : ''}. Every sponsor-papered bill on this coverage rides one claim paper.`}
                actions={unclaimed > 0 && can('B9.4.create') && (
                    <Button size="sm" onClick={prepareClaim}>
                        <FileText className="h-4 w-4" /> Prepare claim ({unclaimed})
                    </Button>
                )}>
                {invoices.length === 0 ? (
                    <EmptyState icon={Building2} title="No bills"
                        description="Nothing has been papered to this coverage yet." />
                ) : (
                    <DataTable columns={invoiceCols} data={invoices} pageSize={15} searchPlaceholder="Filter…" />
                )}
            </Section>

            <Section title="Claims" className="mt-4"
                description="CLM- paper sent to this sponsor — draft → submitted.">
                {claims.length === 0 ? (
                    <EmptyState icon={Send} title="No claims yet"
                        description="Prepare one above — it covers every unclaimed bill on this coverage." />
                ) : (
                    <DataTable columns={claimCols} data={claims} pageSize={10} searchPlaceholder="Filter…" />
                )}
            </Section>
        </AppLayout>
    );
}
