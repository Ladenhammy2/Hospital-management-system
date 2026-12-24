import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { Building2, Calendar, Download, Filter, Scale, Users } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { DataTable } from '@/src/components/data-display/data-table';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatCurrency, formatDate } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const inputClass = 'h-9 rounded-md border border-input bg-white px-3 text-sm shadow-sm';

export default function ArApIndex({ report, filters }) {
    const { can } = usePermissions();
    const [asOf, setAsOf] = useState(filters.as_of ?? '');
    const [activeTab, setActiveTab] = useState('patient_ar');

    const applyFilter = (e) => {
        e.preventDefault();
        router.get(url('finance/ar-ap'), { as_of: asOf }, { preserveState: true });
    };

    const patientColumns = [
        {
            accessorKey: 'number',
            header: 'Invoice #',
            cell: ({ row }) => (
                <Link
                    href={url(`billing/invoices/${row.original.id}`)}
                    className="font-mono font-medium text-primary hover:underline"
                >
                    {row.original.number}
                </Link>
            ),
        },
        {
            accessorKey: 'debtor',
            header: 'Patient / Debtor',
            cell: ({ row }) => (
                <div>
                    <div className="font-medium text-foreground">{row.original.debtor}</div>
                    {row.original.mrn && <div className="font-mono text-xs text-muted-foreground">{row.original.mrn}</div>}
                </div>
            ),
        },
        {
            accessorKey: 'date',
            header: 'Billed Date',
            cell: ({ getValue }) => formatDate(getValue()),
        },
        {
            accessorKey: 'age_days',
            header: 'Age',
            cell: ({ row }) => (
                <div>
                    <span className="font-mono font-semibold">{row.original.age_days}d</span>
                    <Badge
                        variant={row.original.age_days > 90 ? 'destructive' : row.original.age_days > 60 ? 'warning' : 'secondary'}
                        className="ml-2 text-[10px]"
                    >
                        {row.original.bucket.replace('_', '-')}
                    </Badge>
                </div>
            ),
        },
        {
            accessorKey: 'total',
            header: 'Billed',
            cell: ({ getValue }) => <MoneyDisplay amount={getValue()} />,
        },
        {
            accessorKey: 'paid',
            header: 'Paid',
            cell: ({ getValue }) => <MoneyDisplay amount={getValue()} />,
        },
        {
            accessorKey: 'due',
            header: 'Outstanding',
            cell: ({ getValue }) => <span className="font-semibold text-destructive"><MoneyDisplay amount={getValue()} /></span>,
        },
    ];

    const insurerColumns = [
        {
            accessorKey: 'number',
            header: 'Claim #',
            cell: ({ row }) => (
                <Link
                    href={url(`billing/claims/${row.original.id}`)}
                    className="font-mono font-medium text-primary hover:underline"
                >
                    {row.original.number}
                </Link>
            ),
        },
        {
            accessorKey: 'debtor',
            header: 'Insurer / Sponsor',
            cell: ({ getValue }) => <span className="font-medium text-foreground">{getValue()}</span>,
        },
        {
            accessorKey: 'date',
            header: 'Claim Date',
            cell: ({ getValue }) => formatDate(getValue()),
        },
        {
            accessorKey: 'age_days',
            header: 'Age',
            cell: ({ row }) => (
                <div>
                    <span className="font-mono font-semibold">{row.original.age_days}d</span>
                    <Badge
                        variant={row.original.age_days > 90 ? 'destructive' : row.original.age_days > 60 ? 'warning' : 'secondary'}
                        className="ml-2 text-[10px]"
                    >
                        {row.original.bucket.replace('_', '-')}
                    </Badge>
                </div>
            ),
        },
        {
            accessorKey: 'total',
            header: 'Claimed',
            cell: ({ getValue }) => <MoneyDisplay amount={getValue()} />,
        },
        {
            accessorKey: 'paid',
            header: 'Remitted',
            cell: ({ getValue }) => <MoneyDisplay amount={getValue()} />,
        },
        {
            accessorKey: 'due',
            header: 'Outstanding',
            cell: ({ getValue }) => <span className="font-semibold text-destructive"><MoneyDisplay amount={getValue()} /></span>,
        },
    ];

    const supplierColumns = [
        {
            accessorKey: 'number',
            header: 'Invoice #',
            cell: ({ row }) => (
                <Link
                    href={url(`procurement/invoices/${row.original.id}`)}
                    className="font-mono font-medium text-primary hover:underline"
                >
                    {row.original.number}
                </Link>
            ),
        },
        {
            accessorKey: 'creditor',
            header: 'Supplier',
            cell: ({ getValue }) => <span className="font-medium text-foreground">{getValue()}</span>,
        },
        {
            accessorKey: 'date',
            header: 'Invoice Date',
            cell: ({ getValue }) => formatDate(getValue()),
        },
        {
            accessorKey: 'age_days',
            header: 'Age',
            cell: ({ row }) => (
                <div>
                    <span className="font-mono font-semibold">{row.original.age_days}d</span>
                    <Badge
                        variant={row.original.age_days > 90 ? 'destructive' : row.original.age_days > 60 ? 'warning' : 'secondary'}
                        className="ml-2 text-[10px]"
                    >
                        {row.original.bucket.replace('_', '-')}
                    </Badge>
                </div>
            ),
        },
        {
            accessorKey: 'total',
            header: 'Invoice Total',
            cell: ({ getValue }) => <MoneyDisplay amount={getValue()} />,
        },
        {
            accessorKey: 'paid',
            header: 'Paid',
            cell: ({ getValue }) => <MoneyDisplay amount={getValue()} />,
        },
        {
            accessorKey: 'due',
            header: 'Balance Due',
            cell: ({ getValue }) => <span className="font-semibold text-destructive"><MoneyDisplay amount={getValue()} /></span>,
        },
    ];

    return (
        <AppLayout
            title="Receivables & Payables Aging"
            description="B12.2 — Derived AR and AP aging schedules (F-10). All figures calculated from live ledger documents."
            breadcrumbs={[{ label: 'Finance' }, { label: 'Receivables & Payables' }]}
            actions={
                can('B12.2.export') && (
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={() => {
                            window.location.href = url(`finance/ar-ap-export?as_of=${asOf}&type=all`);
                        }}
                    >
                        <Download className="mr-1 h-4 w-4" /> Export All CSV
                    </Button>
                )
            }
        >
            <div className="mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <StatCard
                    title="Total Receivables (AR)"
                    value={<MoneyDisplay amount={report.summary.total_ar} />}
                    hint={`Patients: ${formatCurrency(report.summary.patient_ar)} · Insurers: ${formatCurrency(report.summary.insurer_ar)}`}
                />
                <StatCard
                    title="Total Payables (AP)"
                    value={<MoneyDisplay amount={report.summary.total_ap} />}
                    hint="Open matched supplier invoices"
                />
                <StatCard
                    title="Net Working Position"
                    value={<MoneyDisplay amount={report.summary.net_working_capital} />}
                    hint="Total Receivables minus Total Payables"
                />
                <StatCard
                    title="Held Deposits (Memo)"
                    value={<MoneyDisplay amount={report.summary.open_deposits_memo} />}
                    hint="Patient funds available for application"
                />
            </div>

            {/* As Of Filter */}
            <Section title="Report As Of Date" className="mb-6">
                <form onSubmit={applyFilter} className="flex items-center gap-3">
                    <input
                        type="date"
                        className={inputClass}
                        value={asOf}
                        onChange={(e) => setAsOf(e.target.value)}
                    />
                    <Button type="submit" size="sm" variant="outline">
                        <Filter className="mr-1 h-3.5 w-3.5" /> Recalculate Aging
                    </Button>
                </form>
            </Section>

            {/* Aging Bracket Comparison Card */}
            <Section title="Aging Brackets Summary" className="mb-8">
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="border-b text-left text-xs text-muted-foreground">
                                <th className="py-2.5">Schedule</th>
                                <th className="py-2.5 text-right">Current (0–30d)</th>
                                <th className="py-2.5 text-right">31–60 Days</th>
                                <th className="py-2.5 text-right">61–90 Days</th>
                                <th className="py-2.5 text-right">&gt; 90 Days</th>
                                <th className="py-2.5 text-right font-bold text-foreground">Total Balance</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr className="border-b">
                                <td className="py-2.5 font-medium">Patient Receivables</td>
                                <td className="py-2.5 text-right font-mono"><MoneyDisplay amount={report.patient_ar.buckets.current} /></td>
                                <td className="py-2.5 text-right font-mono"><MoneyDisplay amount={report.patient_ar.buckets['31_60']} /></td>
                                <td className="py-2.5 text-right font-mono"><MoneyDisplay amount={report.patient_ar.buckets['61_90']} /></td>
                                <td className="py-2.5 text-right font-mono text-destructive"><MoneyDisplay amount={report.patient_ar.buckets['90_plus']} /></td>
                                <td className="py-2.5 text-right font-mono font-bold"><MoneyDisplay amount={report.patient_ar.buckets.total} /></td>
                            </tr>
                            <tr className="border-b">
                                <td className="py-2.5 font-medium">Insurer / Sponsor Claims</td>
                                <td className="py-2.5 text-right font-mono"><MoneyDisplay amount={report.insurer_ar.buckets.current} /></td>
                                <td className="py-2.5 text-right font-mono"><MoneyDisplay amount={report.insurer_ar.buckets['31_60']} /></td>
                                <td className="py-2.5 text-right font-mono"><MoneyDisplay amount={report.insurer_ar.buckets['61_90']} /></td>
                                <td className="py-2.5 text-right font-mono text-destructive"><MoneyDisplay amount={report.insurer_ar.buckets['90_plus']} /></td>
                                <td className="py-2.5 text-right font-mono font-bold"><MoneyDisplay amount={report.insurer_ar.buckets.total} /></td>
                            </tr>
                            <tr className="border-b">
                                <td className="py-2.5 font-medium">Supplier Payables (AP)</td>
                                <td className="py-2.5 text-right font-mono"><MoneyDisplay amount={report.supplier_ap.buckets.current} /></td>
                                <td className="py-2.5 text-right font-mono"><MoneyDisplay amount={report.supplier_ap.buckets['31_60']} /></td>
                                <td className="py-2.5 text-right font-mono"><MoneyDisplay amount={report.supplier_ap.buckets['61_90']} /></td>
                                <td className="py-2.5 text-right font-mono text-destructive"><MoneyDisplay amount={report.supplier_ap.buckets['90_plus']} /></td>
                                <td className="py-2.5 text-right font-mono font-bold"><MoneyDisplay amount={report.supplier_ap.buckets.total} /></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </Section>

            {/* Tab navigation */}
            <div className="mb-4 flex border-b">
                <button
                    type="button"
                    onClick={() => setActiveTab('patient_ar')}
                    className={`border-b-2 px-4 py-2.5 text-sm font-medium transition-colors ${
                        activeTab === 'patient_ar'
                            ? 'border-primary text-primary'
                            : 'border-transparent text-muted-foreground hover:text-foreground'
                    }`}
                >
                    <span className="flex items-center gap-1.5">
                        <Users className="h-4 w-4" /> Patient Receivables ({report.patient_ar.rows.length})
                    </span>
                </button>
                <button
                    type="button"
                    onClick={() => setActiveTab('insurer_ar')}
                    className={`border-b-2 px-4 py-2.5 text-sm font-medium transition-colors ${
                        activeTab === 'insurer_ar'
                            ? 'border-primary text-primary'
                            : 'border-transparent text-muted-foreground hover:text-foreground'
                    }`}
                >
                    <span className="flex items-center gap-1.5">
                        <Building2 className="h-4 w-4" /> Insurer / Sponsor Claims ({report.insurer_ar.rows.length})
                    </span>
                </button>
                <button
                    type="button"
                    onClick={() => setActiveTab('supplier_ap')}
                    className={`border-b-2 px-4 py-2.5 text-sm font-medium transition-colors ${
                        activeTab === 'supplier_ap'
                            ? 'border-primary text-primary'
                            : 'border-transparent text-muted-foreground hover:text-foreground'
                    }`}
                >
                    <span className="flex items-center gap-1.5">
                        <Scale className="h-4 w-4" /> Supplier Payables ({report.supplier_ap.rows.length})
                    </span>
                </button>
            </div>

            {/* Tab contents */}
            {activeTab === 'patient_ar' && (
                <Section title="Patient Receivables Schedule" description="Unpaid patient bills grouped into aging categories.">
                    <DataTable
                        columns={patientColumns}
                        data={report.patient_ar.rows}
                        globalFilterPlaceholder="Search patients or invoice #…"
                    />
                </Section>
            )}

            {activeTab === 'insurer_ar' && (
                <Section title="Corporate & Insurer Claims Schedule" description="Submitted claims awaiting insurer remittance.">
                    <DataTable
                        columns={insurerColumns}
                        data={report.insurer_ar.rows}
                        globalFilterPlaceholder="Search insurers or claim #…"
                    />
                </Section>
            )}

            {activeTab === 'supplier_ap' && (
                <Section title="Supplier Accounts Payable Schedule" description="Matched supplier bills awaiting payment.">
                    <DataTable
                        columns={supplierColumns}
                        data={report.supplier_ap.rows}
                        globalFilterPlaceholder="Search suppliers or invoice #…"
                    />
                </Section>
            )}
        </AppLayout>
    );
}
