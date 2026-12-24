import { Cake, PersonStanding, UserPlus, Users } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { EmptyState } from '@/src/components/ui/feedback';
import { ReportToolbar } from '@/src/components/reports';
import { formatDate, formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

/** B14.3 — Demographic reports: who registered inside the window plus
 *  the registered-base census at the window end (merged records
 *  excluded — duplicates, not people). Age bands come from the shared
 *  clinic.report_age_bands config. */
export default function Demographics({ filters, report }) {
    const s = report.summary;

    const dayColumns = [
        { accessorKey: 'date', header: 'Date', cell: ({ getValue }) => <span className="text-xs">{formatDate(getValue())}</span> },
        { accessorKey: 'count', header: 'Registrations', cell: ({ getValue }) => <span className="text-xs">{formatNumber(getValue())}</span> },
    ];

    const locationColumns = [
        {
            accessorKey: 'location', header: 'Location',
            cell: ({ row }) => (
                <span className="text-xs font-medium">{row.original.location}
                    {row.original.level && <span className="ml-1.5 text-[10px] uppercase text-muted-foreground">{row.original.level}</span>}
                </span>
            ),
        },
        { accessorKey: 'count', header: 'Patients', cell: ({ getValue }) => <span className="text-xs">{formatNumber(getValue())}</span> },
    ];

    const ageSexTable = (grid, emptyText) => (
        <table className="w-full text-sm">
            <thead>
                <tr className="border-b text-left text-xs text-muted-foreground">
                    <th className="py-2">Age band</th>
                    <th className="py-2 text-right">Male</th>
                    <th className="py-2 text-right">Female</th>
                    <th className="py-2 text-right">Other</th>
                    <th className="py-2 text-right">Total</th>
                </tr>
            </thead>
            <tbody>
                {grid.map((r) => (
                    <tr key={r.band} className="border-b last:border-0">
                        <td className="py-2 text-xs font-medium">{r.band}</td>
                        <td className="py-2 text-right text-xs">{formatNumber(r.male)}</td>
                        <td className="py-2 text-right text-xs">{formatNumber(r.female)}</td>
                        <td className="py-2 text-right text-xs">{formatNumber(r.other)}</td>
                        <td className="py-2 text-right text-xs font-semibold">{formatNumber(r.total)}</td>
                    </tr>
                ))}
                {grid.length === 0 && (
                    <tr><td colSpan={5} className="py-4 text-center text-sm text-muted-foreground">{emptyText}</td></tr>
                )}
            </tbody>
        </table>
    );

    const nameCountTable = (rows, nameHeader, emptyText) => (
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
                    <tr><td colSpan={2} className="py-4 text-center text-sm text-muted-foreground">{emptyText}</td></tr>
                )}
            </tbody>
        </table>
    );

    return (
        <AppLayout
            title="Demographic reports"
            description="B14.3 — registrations inside the window plus the registered-base census at the window end."
            breadcrumbs={[{ label: 'Reports', href: url('reports') }, { label: 'Demographic reports' }]}
        >
            <ReportToolbar
                route="reports/demographics"
                filters={filters}
                export={{ cap: 'B14.3.export', url: 'reports/demographics-export' }}
            />

            <div className="mb-4 grid grid-cols-2 gap-4 lg:grid-cols-4">
                <StatCard title="Registered in window" value={formatNumber(s.registered)} icon={UserPlus} />
                <StatCard title="Registered base" value={formatNumber(s.census)} icon={Users} />
                <StatCard title="Median age" value={s.median_age_years !== null ? `${s.median_age_years} y` : '—'} icon={Cake} />
                <StatCard title="Female share" value={s.female_pct !== null ? `${s.female_pct}%` : '—'} icon={PersonStanding} />
            </div>

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div className="lg:col-span-2 space-y-4">
                    <Section title="Registrations by day" description="New patient records created per day in the window.">
                        <DataTable columns={dayColumns} data={report.window.byDay} pageSize={15}
                            empty={<EmptyState icon={UserPlus} title="No registrations" description="No patients registered in this window." />} />
                    </Section>

                    <Section title="Age × sex — registrations in window" description="Who registered during the selected range.">
                        {ageSexTable(report.window.ageSex, 'No registrations in this window.')}
                    </Section>

                    <Section title="Age × sex — registered base" description="The whole register as it stood at the window end (merged records excluded).">
                        {ageSexTable(report.census.ageSex, 'No patients on the register.')}
                    </Section>
                </div>

                <div className="space-y-4">
                    <Section title="By category" description="Payer category of patients registered in the window.">
                        {nameCountTable(report.window.byCategory, 'Category', 'No registrations in this window.')}
                    </Section>
                    <Section title="By referral source" description="How the window's registrants heard of or were sent to the facility.">
                        {nameCountTable(report.window.byReferralSource, 'Source', 'No registrations in this window.')}
                    </Section>
                    <Section title="By location — window" description="Where the window's registrants live (recorded location).">
                        <DataTable columns={locationColumns} data={report.window.byLocation} pageSize={10}
                            empty={<EmptyState icon={Users} title="No registrations" description="No patients registered in this window." />} />
                    </Section>
                    <Section title="By location — base">
                        <DataTable columns={locationColumns} data={report.census.byLocation} pageSize={10}
                            empty={<EmptyState icon={Users} title="Empty register" description="No patients on the register." />} />
                    </Section>
                </div>
            </div>
        </AppLayout>
    );
}
