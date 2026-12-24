import { Banknote, FileText, HandCoins, Landmark, BadgePercent, Scale } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { EmptyState } from '@/src/components/ui/feedback';
import { ReportToolbar } from '@/src/components/reports';
import { formatCurrency, formatDate, formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const cell = (v) => <span className="text-xs">{v ?? '—'}</span>;
const money = (v) => <span className="text-xs">{formatCurrency(v)}</span>;

/** B14.5 — Revenue consolidation: the accrual rollup. Billed = items
 *  on non-cancelled invoices raised in-window; collected = posted
 *  receipts received in-window (B9.9's cash lens at summary level);
 *  outstanding = the window invoices' remaining balance (aging lives
 *  in B9.10/B12.2). */
export default function Revenue({ filters, report }) {
    const s = report.summary;

    const lineColumns = [
        { accessorKey: 'line', header: 'Service line', cell: ({ getValue }) => <span className="text-xs font-medium">{getValue()}</span> },
        { accessorKey: 'billed', header: 'Billed', cell: ({ getValue }) => money(getValue()) },
        { accessorKey: 'share', header: 'Share', cell: ({ getValue }) => cell(`${getValue()}%`) },
    ];
    const payerColumns = [
        { accessorKey: 'payer', header: 'Payer', cell: ({ getValue }) => <span className="text-xs font-medium">{getValue()}</span> },
        { accessorKey: 'billed', header: 'Billed', cell: ({ getValue }) => money(getValue()) },
        { accessorKey: 'share', header: 'Share', cell: ({ getValue }) => cell(`${getValue()}%`) },
    ];
    const sponsorColumns = [
        { accessorKey: 'sponsor', header: 'Sponsor', cell: ({ getValue }) => cell(getValue()) },
        { accessorKey: 'billed', header: 'Billed', cell: ({ getValue }) => money(getValue()) },
    ];
    const dayColumns = [
        { accessorKey: 'date', header: 'Date', cell: ({ getValue }) => <span className="text-xs">{formatDate(getValue())}</span> },
        { accessorKey: 'net', header: 'Net billed', cell: ({ getValue }) => money(getValue()) },
    ];
    const methodColumns = [
        { accessorKey: 'method', header: 'Method', cell: ({ getValue }) => cell(getValue()) },
        { accessorKey: 'receipts', header: 'Receipts', cell: ({ getValue }) => cell(formatNumber(getValue())) },
        { accessorKey: 'total', header: 'Collected', cell: ({ getValue }) => money(getValue()) },
    ];
    const discountColumns = [
        { accessorKey: 'kind', header: 'Kind', cell: ({ getValue }) => cell(getValue()) },
        { accessorKey: 'invoice', header: 'Invoice', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}</span> },
        { accessorKey: 'reason', header: 'Reason', cell: ({ getValue }) => cell(getValue()) },
        { accessorKey: 'amount', header: 'Amount', cell: ({ getValue }) => money(getValue()) },
        { accessorKey: 'decided_at', header: 'Decided', cell: ({ getValue }) => cell(getValue() ? formatDate(getValue()) : '—') },
    ];

    const emptyRevenue = <EmptyState icon={Banknote} title="No revenue" description="Nothing billed in this window." />;

    return (
        <AppLayout
            title="Revenue report"
            description="B14.5 — accrual revenue: billed by service line and payer, collections, discounts, and the window's open balance."
            breadcrumbs={[{ label: 'Reports', href: url('reports') }, { label: 'Revenue report' }]}
        >
            <ReportToolbar
                route="reports/revenue"
                filters={filters}
                export={{ cap: 'B14.5.export', url: 'reports/revenue-export' }}
            />

            <div className="mb-4 grid grid-cols-2 gap-4 lg:grid-cols-6">
                <StatCard title="Gross billed" value={formatCurrency(s.gross)} icon={FileText} />
                <StatCard title="Discounts" value={formatCurrency(s.discounts)} icon={BadgePercent} />
                <StatCard title="Net billed" value={formatCurrency(s.net)} icon={Banknote} />
                <StatCard title="Collected" value={formatCurrency(s.collected)} icon={HandCoins} />
                <StatCard title="Outstanding" value={formatCurrency(s.outstanding)} icon={Scale} />
                <StatCard title="Sponsor share" value={`${s.sponsor_pct}%`} icon={Landmark} />
            </div>

            <div className="mb-4 grid grid-cols-1 gap-4 lg:grid-cols-2">
                <Section title="By service line" description="Net billed per revenue line — credits and discount contra lines included at face value.">
                    <DataTable columns={lineColumns} data={report.byLine} pageSize={10} empty={emptyRevenue} />
                </Section>
                <Section title="By payer" description="Patient vs sponsor (credit) billing.">
                    <DataTable columns={payerColumns} data={report.byPayer} pageSize={10} empty={emptyRevenue} />
                </Section>
            </div>

            <div className="mb-4 grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div className="lg:col-span-2">
                    <Section title="Daily net billed" description="Accrual trend — invoice raised date, not payment date.">
                        <DataTable columns={dayColumns} data={report.byDay} pageSize={15} empty={emptyRevenue} />
                    </Section>
                </div>
                <Section title="Collections by method" description="Posted receipts in-window (the B9.9 cash lens).">
                    <DataTable columns={methodColumns} data={report.collections} pageSize={10}
                        empty={<EmptyState icon={HandCoins} title="No collections" description="No posted receipts in this window." />} />
                </Section>
            </div>

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
                <Section title="Sponsor mix" description="Credit billing by sponsor.">
                    <DataTable columns={sponsorColumns} data={report.bySponsor} pageSize={10}
                        empty={<EmptyState icon={Landmark} title="No sponsor billing" description="No sponsor-payer lines in this window." />} />
                </Section>
                <Section title="Discounts & waivers" description="Approved concessions decided in-window — the leakage register (F-4 reasons mandatory).">
                    <DataTable columns={discountColumns} data={report.discounts} pageSize={10}
                        empty={<EmptyState icon={BadgePercent} title="No concessions" description="No approved discounts in this window." />} />
                </Section>
            </div>
        </AppLayout>
    );
}
