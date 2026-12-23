import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { Building2, FileText, Landmark, Send } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { DateRangePicker } from '@/src/components/ui/inputs';
import { EmptyState } from '@/src/components/ui/feedback';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const STATUS_OPTS = [
    { value: 'open', label: 'Open (unpaid + part-paid)' },
    { value: 'unpaid', label: 'Unpaid' },
    { value: 'part_paid', label: 'Part-paid' },
    { value: 'paid', label: 'Paid' },
    { value: 'cancelled', label: 'Cancelled' },
    { value: 'all', label: 'All' },
];

const statusVariant = { unpaid: 'warning', part_paid: 'info', paid: 'success', cancelled: 'destructive' };
const claimVariant = { draft: 'secondary', submitted: 'info', paid: 'success', denied: 'destructive' };

/** B9.12 — Later Billing: the corporate / sponsor AR desk. Bills
 *  papered to coverage (B9.5) queue grouped per patient coverage —
 *  one claim paper settles the whole set (B9.4). */
export default function LaterBilling({ rows, filters, stats, sponsors }) {
    const { can } = usePermissions();
    const [q, setQ] = useState(filters.q || '');
    const [status, setStatus] = useState(filters.status || 'open');
    const [sponsor, setSponsor] = useState(filters.sponsor ? String(filters.sponsor) : '');

    const apply = (over = {}) => router.get(url('billing/later-billing'), {
        q: over.q ?? q,
        status: over.status ?? status,
        sponsor: 'sponsor' in over ? (over.sponsor || undefined) : (sponsor || undefined),
        from: 'from' in over ? (over.from || undefined) : (filters?.from || undefined),
        to: 'to' in over ? (over.to || undefined) : (filters?.to || undefined),
    }, { preserveState: true, preserveScroll: true });

    const prepareClaim = (key) => router.post(url(`billing/later-billing/${key}/claim`), {}, { preserveScroll: true });
    const submitClaim = (id) => router.post(url(`billing/claims/${id}/submit`), {}, { preserveScroll: true });

    const columns = [
        {
            accessorKey: 'patient', header: 'Patient',
            cell: ({ row }) => (
                <div>
                    <Link href={url(`billing/later-billing/${row.original.key}`)}
                        className="font-medium text-primary hover:underline">
                        {row.original.patient}
                    </Link>
                    {row.original.mrn && <div className="text-xs text-muted-foreground font-mono">{row.original.mrn}</div>}
                </div>
            ),
        },
        {
            accessorKey: 'sponsor', header: 'Sponsor',
            cell: ({ row }) => (
                <div>
                    <Badge variant="info">{row.original.sponsor ?? '—'}</Badge>
                    {row.original.member_no && (
                        <div className="mt-0.5 text-xs text-muted-foreground font-mono">{row.original.member_no}</div>
                    )}
                </div>
            ),
        },
        {
            accessorKey: 'invoices', header: 'Bills',
            cell: ({ row }) => (
                <div>
                    <div className="flex flex-wrap gap-x-2 gap-y-0.5">
                        {row.original.invoices.map((inv) => (
                            <Link key={inv.id} href={url(`billing/invoices/${inv.id}`)}
                                className="font-mono text-xs text-primary hover:underline">
                                {inv.number}
                            </Link>
                        ))}
                    </div>
                    <div className="mt-0.5 text-xs text-muted-foreground">
                        {row.original.count} bill{row.original.count === 1 ? '' : 's'} — one claim paper
                    </div>
                </div>
            ),
        },
        {
            accessorKey: 'last', header: 'Last billed',
            cell: ({ getValue }) => <span className="text-sm">{formatDateTime(getValue())}</span>,
        },
        { accessorKey: 'billed', header: 'Billed', cell: ({ getValue }) => <MoneyDisplay amount={getValue()} /> },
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
            cell: ({ row }) => row.original.claim
                ? (
                    <div>
                        <span className="font-mono text-xs">{row.original.claim.number}</span>{' '}
                        <Badge variant={claimVariant[row.original.claim.status] ?? 'outline'}>
                            {row.original.claim.status}
                        </Badge>
                    </div>
                )
                : <span className="text-xs text-muted-foreground">—</span>,
        },
        {
            id: 'actions', header: '',
            cell: ({ row }) => {
                const { claim, unclaimed, key } = row.original;
                return (
                    <div className="flex justify-end gap-2">
                        {unclaimed > 0 && can('B9.4.create') && (
                            <Button size="sm" variant="outline" onClick={() => prepareClaim(key)}>
                                <FileText className="h-4 w-4" /> Prepare claim
                            </Button>
                        )}
                        {claim?.status === 'draft' && can('B9.4.edit') && (
                            <Button size="sm" variant="outline" onClick={() => submitClaim(claim.id)}>
                                <Send className="h-4 w-4" /> Submit claim
                            </Button>
                        )}
                    </div>
                );
            },
        },
    ];

    return (
        <AppLayout
            title="Later billing"
            description="B9.12 — sponsor-papered bills (B9.5) grouped per patient coverage; one claim paper settles the set."
            breadcrumbs={[{ label: 'Billing' }, { label: 'Later Billing' }]}
        >
            <div className="mb-4 grid grid-cols-4 gap-4">
                <StatCard title="Open corporate bills" value={stats.open} icon={Building2} />
                <StatCard title="Corporate AR" value={<MoneyDisplay amount={stats.outstanding} />} icon={Landmark} />
                <StatCard title="Awaiting claim" value={stats.unclaimed} icon={FileText} />
                <StatCard title="Claimed (submitted)" value={<MoneyDisplay amount={stats.claimed} />} icon={Send} />
            </div>

            <Section title="Corporate / sponsor bills"
                description="One row per patient coverage — the unit a claim paper goes out on. Prepare and submit it from here.">
                <div className="mb-3 flex flex-wrap items-center gap-2">
                    <input value={q} onChange={(e) => setQ(e.target.value)}
                        onKeyDown={(e) => e.key === 'Enter' && apply()}
                        placeholder="Invoice, patient, MRN or sponsor…"
                        className="h-9 w-64 rounded-md border border-input bg-white px-3 text-sm shadow-sm" />
                    <SearchableSelect value={status} onChange={(v) => { setStatus(v); apply({ status: v }); }}
                        options={STATUS_OPTS} className="w-52" />
                    <SearchableSelect value={sponsor} onChange={(v) => { setSponsor(v); apply({ sponsor: v }); }}
                        options={sponsors.map((s) => ({ value: String(s.id), label: s.name }))}
                        placeholder="All sponsors" className="w-56" />
                    <DateRangePicker className="w-72" value={{ from: filters?.from ?? '', to: filters?.to ?? '' }}
                        onChange={(r) => apply({ from: r.from, to: r.to })} />
                    <Button variant="outline" onClick={() => apply()}>Search</Button>
                </div>

                {rows.length === 0 ? (
                    <EmptyState icon={Building2} title="No corporate bills"
                        description={status === 'open'
                            ? 'No sponsor-papered bills are waiting — assign a bill to a sponsor (B9.5) from its invoice page.'
                            : 'Nothing matches the current filters.'} />
                ) : (
                    <DataTable columns={columns} data={rows} pageSize={15}
                        searchPlaceholder="Filter…" />
                )}
            </Section>
        </AppLayout>
    );
}
