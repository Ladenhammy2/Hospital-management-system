import { Link } from '@inertiajs/react';
import {
    Activity, AlertTriangle, ArrowRight, Banknote, FlaskConical, Hourglass,
    Receipt, Stethoscope, Users, Wallet,
} from 'lucide-react';
import {
    Bar, BarChart, CartesianGrid, Legend, Line, LineChart,
    ResponsiveContainer, Tooltip, XAxis, YAxis,
} from 'recharts';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { ChartCard } from '@/src/components/data-display/charts';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { EmptyState } from '@/src/components/ui/feedback';
import { ReportToolbar } from '@/src/components/reports';
import { formatCurrency, formatDate, formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const money = (v) => <span className="text-xs font-medium">{formatCurrency(v)}</span>;
const num = (v) => <span className="text-xs">{formatNumber(v)}</span>;

function Kpi({ href, children }) {
    return <Link href={url(href)} className="block transition-transform hover:-translate-y-0.5">{children}</Link>;
}
function Drill({ href }) {
    return <Link href={url(href)} className="inline-flex items-center gap-1 text-xs font-medium text-[#0d6b58] hover:underline">
        View report <ArrowRight className="h-3 w-3" />
    </Link>;
}

/** B14.11 — Management dashboard: headline tiles CONSUMED from the
 *  B14 report services (a tile and its report share one definition)
 *  with links through for drill-down. View-only — exporting stays
 *  with the owning reports. */
export default function Statistics({ filters, report }) {
    const k = report.kpis;

    const doctorColumns = [
        { accessorKey: 'doctor', header: 'Doctor', cell: ({ getValue }) => <span className="text-xs font-medium">{getValue()}</span> },
        { accessorKey: 'consults', header: 'Consults', cell: ({ getValue }) => num(getValue()) },
    ];
    const dxColumns = [
        { accessorKey: 'code', header: 'ICD', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}</span> },
        { accessorKey: 'name', header: 'Disease', cell: ({ getValue }) => <span className="text-xs">{getValue()}</span> },
        { accessorKey: 'cases', header: 'Cases', cell: ({ getValue }) => num(getValue()) },
    ];
    const lineColumns = [
        { accessorKey: 'line', header: 'Service line', cell: ({ getValue }) => <span className="text-xs font-medium">{getValue()}</span> },
        { accessorKey: 'billed', header: 'Net billed', cell: ({ getValue }) => money(getValue()) },
        { accessorKey: 'share', header: 'Share', cell: ({ getValue }) => <span className="text-xs">{getValue()}%</span> },
    ];

    const alerts = report.alerts.filter((a) => a.count > 0);

    return (
        <AppLayout title="Management dashboard">
            <ReportToolbar route="statistics" filters={filters} />

            {/* KPI strip — each tile links to its owning report */}
            <div className="mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <Kpi href="reports/daily-opd"><StatCard title="Attendances" value={formatNumber(k.attendances)} icon={Users}
                    hint={`${formatNumber(k.new)} new · ${formatNumber(k.revisit)} revisit`} /></Kpi>
                <Kpi href="reports/doctor-performance"><StatCard title="Consultations" value={formatNumber(k.consults)} icon={Stethoscope}
                    hint={k.wait_avg_minutes === null ? 'wait n/a' : `avg wait ${k.wait_avg_minutes} min`} /></Kpi>
                <Kpi href="reports/revenue"><StatCard title="Net billed" value={formatCurrency(k.net_billed)} icon={Receipt}
                    hint={`collected ${formatCurrency(k.collected)}`} /></Kpi>
                <Kpi href="billing/reports/debtors"><StatCard title="Receivables" value={formatCurrency(k.receivables)} icon={Wallet}
                    hint="open invoice balance" /></Kpi>
                <Kpi href="reports/lab-workload"><StatCard title="Lab on-target" icon={FlaskConical}
                    value={k.lab_on_target === null ? '—' : `${k.lab_on_target}%`}
                    hint={k.lab_avg_tat_h === null ? 'no results validated' : `avg e2e ${k.lab_avg_tat_h} h`} /></Kpi>
            </div>

            {/* Trends */}
            <div className="mb-6 grid gap-4 lg:grid-cols-2">
                <ChartCard title="Attendances by day" description="New vs revisit (B14.1)">
                    <div className="h-64">
                        <ResponsiveContainer width="100%" height="100%">
                            <LineChart data={report.charts.attendance} margin={{ left: 0, right: 8, top: 8 }}>
                                <CartesianGrid strokeDasharray="3 3" stroke="var(--border)" />
                                <XAxis dataKey="date" tickFormatter={(d) => formatDate(d)} tick={{ fontSize: 11 }} />
                                <YAxis allowDecimals={false} tick={{ fontSize: 11 }} width={36} />
                                <Tooltip labelFormatter={(d) => formatDate(d)} />
                                <Legend />
                                <Line type="monotone" dataKey="total" stroke="#0d6b58" strokeWidth={2} dot={false} name="Total" />
                                <Line type="monotone" dataKey="new" stroke="#2563eb" dot={false} name="New" />
                                <Line type="monotone" dataKey="revisit" stroke="#94a3b8" dot={false} name="Revisit" />
                            </LineChart>
                        </ResponsiveContainer>
                    </div>
                </ChartCard>
                <ChartCard title="Billed vs collected by day" description="Accrual billed (B14.5) vs cash received (B9.9)">
                    <div className="h-64">
                        <ResponsiveContainer width="100%" height="100%">
                            <BarChart data={report.charts.revenue} margin={{ left: 0, right: 8, top: 8 }}>
                                <CartesianGrid strokeDasharray="3 3" stroke="var(--border)" />
                                <XAxis dataKey="date" tickFormatter={(d) => formatDate(d)} tick={{ fontSize: 11 }} />
                                <YAxis tick={{ fontSize: 11 }} width={56} tickFormatter={(v) => formatCurrency(v)} />
                                <Tooltip labelFormatter={(d) => formatDate(d)} formatter={(v) => formatCurrency(v)} />
                                <Legend />
                                <Bar dataKey="billed" fill="#0d6b58" name="Billed" />
                                <Bar dataKey="collected" fill="#94a3b8" name="Collected" />
                            </BarChart>
                        </ResponsiveContainer>
                    </div>
                </ChartCard>
            </div>

            {/* Alerts — only non-zero signals surface */}
            <Section title="Attention" description="Signals needing action — each links to its report" className="mb-6">
                {alerts.length === 0 ? (
                    <EmptyState title="All clear" description="No notifiable cases, lab backlog, expiry risk or stale encounters." />
                ) : (
                    <div className="divide-y">
                        {alerts.map((a) => (
                            <div key={a.key} className="flex items-center justify-between py-3">
                                <div className="flex items-center gap-3">
                                    <AlertTriangle className="h-4 w-4 text-amber-500" />
                                    <span className="text-sm">{a.label}</span>
                                    {a.value != null && <span className="text-xs text-muted-foreground">({formatCurrency(a.value)} at risk)</span>}
                                </div>
                                <div className="flex items-center gap-3">
                                    <Badge variant={a.count > 10 ? 'destructive' : 'warning'}>{formatNumber(a.count)}</Badge>
                                    <Drill href={a.href} />
                                </div>
                            </div>
                        ))}
                    </div>
                )}
            </Section>

            {/* Leaderboards */}
            <div className="grid gap-4 lg:grid-cols-3">
                <Section title="Top doctors" description={<span>Consults this period · <Drill href="reports/doctor-performance" /></span>}>
                    <DataTable columns={doctorColumns} data={report.leaderboards.doctors} />
                </Section>
                <Section title="Top diagnoses" description={<span>Cases this period · <Drill href="reports/morbidity" /></span>}>
                    <DataTable columns={dxColumns} data={report.leaderboards.diagnoses} />
                </Section>
                <Section title="Revenue by line" description={<span>Net billed share · <Drill href="reports/revenue" /></span>}>
                    <DataTable columns={lineColumns} data={report.leaderboards.serviceLines} />
                </Section>
            </div>
        </AppLayout>
    );
}
