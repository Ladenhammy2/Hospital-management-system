import { Ban, Clock, Repeat, UserPlus, Users, Timer } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { EmptyState } from '@/src/components/ui/feedback';
import { ReportToolbar } from '@/src/components/reports';
import { formatDate, formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const TYPE_LABEL = { appointment: 'Appointment', walk_in: 'Walk-in', emergency: 'Emergency' };
const STATUS_LABEL = {
    waiting_triage: 'Waiting triage', in_triage: 'In triage', waiting_doctor: 'Waiting doctor',
    in_consultation: 'In consultation', completed: 'Completed', cancelled: 'Cancelled',
};

const cell = (v) => <span className="text-xs">{formatNumber(v)}</span>;

/** B14.1 — Daily OPD statistics: attendances split new (first-ever
 *  visit at this facility) vs revisit, by type/status/day/referral/
 *  doctor, plus the age × sex MoH return grid and consultation wait. */
export default function DailyOpd({ filters, report }) {
    const s = report.summary;

    const dayColumns = [
        { accessorKey: 'date', header: 'Date', cell: ({ getValue }) => <span className="text-xs">{formatDate(getValue())}</span> },
        { accessorKey: 'total', header: 'Attendances', cell: ({ getValue }) => cell(getValue()) },
        { accessorKey: 'new', header: 'New', cell: ({ getValue }) => cell(getValue()) },
        { accessorKey: 'revisit', header: 'Revisit', cell: ({ getValue }) => cell(getValue()) },
        { accessorKey: 'cancelled', header: 'Cancelled', cell: ({ getValue }) => <span className="text-xs text-red-700">{formatNumber(getValue())}</span> },
    ];

    const doctorColumns = [
        { accessorKey: 'doctor', header: 'Doctor', cell: ({ getValue }) => <span className="text-sm font-medium">{getValue()}</span> },
        { accessorKey: 'total', header: 'Attendances', cell: ({ getValue }) => cell(getValue()) },
        { accessorKey: 'new', header: 'New', cell: ({ getValue }) => cell(getValue()) },
        { accessorKey: 'revisit', header: 'Revisit', cell: ({ getValue }) => cell(getValue()) },
    ];

    const nameCountTable = (rows, nameHeader) => (
        <table className="w-full text-sm">
            <thead>
                <tr className="border-b text-left text-xs text-muted-foreground">
                    <th className="py-2">{nameHeader}</th>
                    <th className="py-2 text-right">Count</th>
                </tr>
            </thead>
            <tbody>
                {rows.map((r) => (
                    <tr key={r.name} className="border-b last:border-0">
                        <td className="py-2 text-xs">{r.name}</td>
                        <td className="py-2 text-right text-xs font-medium">{formatNumber(r.count)}</td>
                    </tr>
                ))}
                {rows.length === 0 && (
                    <tr><td colSpan={2} className="py-4 text-center text-sm text-muted-foreground">None in this window.</td></tr>
                )}
            </tbody>
        </table>
    );

    return (
        <AppLayout
            title="Daily OPD statistics"
            description="B14.1 — outpatient attendances: new (first-ever visit here) vs revisit, by type, referral source, and doctor."
            breadcrumbs={[{ label: 'Reports', href: url('reports') }, { label: 'Daily OPD statistics' }]}
        >
            <ReportToolbar
                route="reports/daily-opd"
                filters={filters}
                export={{ cap: 'B14.1.export', url: 'reports/daily-opd-export' }}
            />

            <div className="mb-4 grid grid-cols-2 gap-4 lg:grid-cols-6">
                <StatCard title="Attendances" value={formatNumber(s.attendances)} icon={Users} />
                <StatCard title="New patients" value={formatNumber(s.new)} icon={UserPlus} />
                <StatCard title="Revisits" value={formatNumber(s.revisit)} icon={Repeat} />
                <StatCard title="Cancelled" value={formatNumber(s.cancelled)} icon={Ban} />
                <StatCard title="Avg wait" value={s.wait_avg_minutes !== null ? `${s.wait_avg_minutes} min` : '—'} icon={Clock} />
                <StatCard title="Median wait" value={s.wait_median_minutes !== null ? `${s.wait_median_minutes} min` : '—'} icon={Timer} />
            </div>

            <div className="mb-4">
                <Section title="New vs revisit by age band" description="The MoH outpatient return grid — attendances per band and sex split by first-ever vs repeat visit.">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="border-b text-left text-xs text-muted-foreground">
                                <th className="py-2" rowSpan={2}>Age band</th>
                                <th className="py-1 text-center" colSpan={3}>New</th>
                                <th className="py-1 text-center" colSpan={3}>Revisit</th>
                                <th className="py-2 text-right" rowSpan={2}>Total</th>
                            </tr>
                            <tr className="border-b text-xs text-muted-foreground">
                                <th className="py-1 text-right">M</th><th className="py-1 text-right">F</th><th className="py-1 text-right">O</th>
                                <th className="py-1 text-right">M</th><th className="py-1 text-right">F</th><th className="py-1 text-right">O</th>
                            </tr>
                        </thead>
                        <tbody>
                            {report.ageSex.map((r) => (
                                <tr key={r.band} className="border-b last:border-0">
                                    <td className="py-2 text-xs font-medium">{r.band}</td>
                                    <td className="py-2 text-right text-xs">{formatNumber(r.male_new)}</td>
                                    <td className="py-2 text-right text-xs">{formatNumber(r.female_new)}</td>
                                    <td className="py-2 text-right text-xs">{formatNumber(r.other_new)}</td>
                                    <td className="py-2 text-right text-xs">{formatNumber(r.male_revisit)}</td>
                                    <td className="py-2 text-right text-xs">{formatNumber(r.female_revisit)}</td>
                                    <td className="py-2 text-right text-xs">{formatNumber(r.other_revisit)}</td>
                                    <td className="py-2 text-right text-xs font-semibold">{formatNumber(r.total)}</td>
                                </tr>
                            ))}
                            {report.ageSex.length === 0 && (
                                <tr><td colSpan={8} className="py-4 text-center text-sm text-muted-foreground">No attendances in this window.</td></tr>
                            )}
                        </tbody>
                    </table>
                </Section>
            </div>

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div className="lg:col-span-2">
                    <Section title="Attendances by day" description="Daily totals across the window — cancelled check-ins shown but excluded from attendances.">
                        <DataTable columns={dayColumns} data={report.byDay} pageSize={15}
                            empty={<EmptyState icon={Users} title="No attendances" description="No visits arrived in this window." />} />
                    </Section>
                </div>
                <div className="space-y-4">
                    <Section title="By visit type">
                        {nameCountTable(report.byType.map((r) => ({ ...r, name: TYPE_LABEL[r.name] ?? r.name })), 'Type')}
                    </Section>
                    <Section title="By referral source">
                        {nameCountTable(report.byReferralSource, 'Source')}
                    </Section>
                    <Section title="By status" description="Includes open-queue and cancelled rows — the full arrival picture.">
                        {nameCountTable(report.byStatus.map((r) => ({ ...r, name: STATUS_LABEL[r.name] ?? r.name })), 'Status')}
                    </Section>
                </div>
            </div>

            <div className="mt-4">
                <Section title="By doctor" description="Attendances per assigned clinician — unassigned check-ins grouped at the end.">
                    <DataTable columns={doctorColumns} data={report.byDoctor} pageSize={10}
                        empty={<EmptyState icon={Users} title="No attendances" description="No visits arrived in this window." />} />
                </Section>
            </div>
        </AppLayout>
    );
}
