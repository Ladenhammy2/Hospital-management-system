import { AlertTriangle, CalendarDays, FileWarning, ShieldAlert } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { EmptyState } from '@/src/components/ui/feedback';
import { ReportToolbar } from '@/src/components/reports';
import { formatDate, formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const cell = (v) => <span className="text-xs">{v ?? '—'}</span>;

/** B14.9 — Notifiable disease surveillance: weekly aggregation plus the
 *  statutory case line list. Reads the C-7 `notifiable` stamp; same
 *  case rules as the morbidity return (primary + provisional, active). */
export default function Notifiable({ filters, report }) {
    const s = report.summary;

    const weekColumns = [
        { accessorKey: 'week', header: 'ISO week', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}</span> },
        { accessorKey: 'week_start', header: 'Week of', cell: ({ getValue }) => <span className="text-xs">{formatDate(getValue())}</span> },
        { accessorKey: 'disease', header: 'Disease', cell: ({ getValue }) => <span className="text-xs font-medium">{getValue()}</span> },
        { accessorKey: 'male', header: 'M', cell: ({ getValue }) => cell(formatNumber(getValue())) },
        { accessorKey: 'female', header: 'F', cell: ({ getValue }) => cell(formatNumber(getValue())) },
        { accessorKey: 'other', header: 'O', cell: ({ getValue }) => cell(formatNumber(getValue())) },
        { accessorKey: 'under5', header: '<5', cell: ({ getValue }) => cell(formatNumber(getValue())) },
        { accessorKey: 'five_plus', header: '≥5', cell: ({ getValue }) => cell(formatNumber(getValue())) },
        { accessorKey: 'age_unknown', header: 'Age ?', cell: ({ getValue }) => cell(formatNumber(getValue())) },
        { accessorKey: 'cases', header: 'Cases', cell: ({ getValue }) => <span className="text-xs font-semibold">{formatNumber(getValue())}</span> },
    ];

    const caseColumns = [
        { accessorKey: 'date', header: 'Date', cell: ({ getValue }) => <span className="text-xs">{formatDate(getValue())}</span> },
        { accessorKey: 'week', header: 'Week', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}</span> },
        { accessorKey: 'disease', header: 'Disease', cell: ({ getValue }) => <span className="text-xs font-medium">{getValue()}</span> },
        { accessorKey: 'mrn', header: 'MRN', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}</span> },
        { accessorKey: 'patient', header: 'Patient', cell: ({ getValue }) => cell(getValue()) },
        { accessorKey: 'age', header: 'Age', cell: ({ getValue }) => cell(getValue()) },
        { accessorKey: 'sex', header: 'Sex', cell: ({ getValue }) => cell(getValue()) },
        { accessorKey: 'doctor', header: 'Doctor', cell: ({ getValue }) => cell(getValue()) },
        { accessorKey: 'visit', header: 'Visit', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}</span> },
    ];

    return (
        <AppLayout
            title="Notifiable disease surveillance"
            description="B14.9 — weekly surveillance over the C-7 notifiable stamp, plus the statutory case line list."
            breadcrumbs={[{ label: 'Reports', href: url('reports') }, { label: 'Notifiable disease' }]}
        >
            <ReportToolbar
                route="reports/notifiable-diseases"
                filters={filters}
                export={{ cap: 'B14.9.export', url: 'reports/notifiable-diseases-export' }}
            />

            <div className="mb-4 grid grid-cols-2 gap-4 lg:grid-cols-4">
                <StatCard title="Cases" value={formatNumber(s.cases)} icon={ShieldAlert} />
                <StatCard title="Diseases" value={formatNumber(s.diseases)} icon={FileWarning} />
                <StatCard title="Weeks with cases" value={formatNumber(s.weeks_with_cases)} icon={CalendarDays} />
                <StatCard title="Latest case" value={s.latest ? formatDate(s.latest) : '—'} icon={AlertTriangle} />
            </div>

            <div className="mb-4">
                <Section title="Weekly surveillance" description="Notifiable cases by ISO week and disease, cut by sex and under-5 status.">
                    <DataTable columns={weekColumns} data={report.byWeek} pageSize={15}
                        empty={<EmptyState icon={ShieldAlert} title="No notifiable cases" description="Nothing stamped notifiable in this window." />} />
                </Section>
            </div>

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div className="lg:col-span-2">
                    <Section title="Case register" description="The statutory line list — one row per notifiable case.">
                        <DataTable columns={caseColumns} data={report.cases} pageSize={15}
                            empty={<EmptyState icon={ShieldAlert} title="No notifiable cases" description="Nothing stamped notifiable in this window." />} />
                    </Section>
                </div>
                <Section title="By disease" description="What's circulating in the window.">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="border-b text-left text-xs text-muted-foreground">
                                <th className="py-2">Disease</th>
                                <th className="py-2 text-right">Cases</th>
                            </tr>
                        </thead>
                        <tbody>
                            {report.byDisease.map((r) => (
                                <tr key={r.disease} className="border-b last:border-0">
                                    <td className="py-2 text-xs">{r.disease}</td>
                                    <td className="py-2 text-right"><Badge variant="warning">{formatNumber(r.cases)}</Badge></td>
                                </tr>
                            ))}
                            {report.byDisease.length === 0 && (
                                <tr><td colSpan={2} className="py-4 text-center text-sm text-muted-foreground">None in this window.</td></tr>
                            )}
                        </tbody>
                    </table>
                </Section>
            </div>
        </AppLayout>
    );
}
