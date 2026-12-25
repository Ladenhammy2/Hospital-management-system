import { Activity, AlertTriangle, CheckCircle2, FlaskConical, Hourglass, Target } from 'lucide-react';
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
const num = (v) => <span className="text-xs">{formatNumber(v)}</span>;
const hrs = (v) => <span className="text-xs">{v === null || v === undefined ? '—' : `${v} h`}</span>;

/** B14.6 — Lab workload & turnaround: items ordered in-window; TAT
 *  rides the pipeline chain (order → collected → received → entered →
 *  validated); % within target is measured against each test's
 *  configured turnaround_hours. Backlog aging is current-state, not
 *  window-bound. */
export default function LabWorkload({ filters, report }) {
    const s = report.summary;

    const stageColumns = [
        { accessorKey: 'stage', header: 'Stage', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}</span> },
        { accessorKey: 'n', header: 'N', cell: ({ getValue }) => num(getValue()) },
        { accessorKey: 'avg_h', header: 'Avg', cell: ({ getValue }) => hrs(getValue()) },
        { accessorKey: 'median_h', header: 'Median', cell: ({ getValue }) => hrs(getValue()) },
        { accessorKey: 'p90_h', header: 'P90', cell: ({ getValue }) => hrs(getValue()) },
    ];
    const funnelColumns = [
        { accessorKey: 'status', header: 'Status', cell: ({ getValue }) => <Badge variant="secondary">{getValue()}</Badge> },
        { accessorKey: 'items', header: 'Items', cell: ({ getValue }) => num(getValue()) },
    ];
    const sectionColumns = [
        { accessorKey: 'section', header: 'Section', cell: ({ getValue }) => <span className="text-xs font-medium">{getValue()}</span> },
        { accessorKey: 'items', header: 'Items', cell: ({ getValue }) => num(getValue()) },
        { accessorKey: 'avg_tat_h', header: 'Avg TAT', cell: ({ getValue }) => hrs(getValue()) },
    ];
    const testColumns = [
        { accessorKey: 'test', header: 'Test', cell: ({ getValue }) => <span className="text-xs font-medium">{getValue()}</span> },
        { accessorKey: 'items', header: 'Items', cell: ({ getValue }) => num(getValue()) },
        { accessorKey: 'avg_tat_h', header: 'Avg TAT', cell: ({ getValue }) => hrs(getValue()) },
        { accessorKey: 'target_h', header: 'Target', cell: ({ getValue }) => hrs(getValue()) },
        { accessorKey: 'pct_met', header: '% met', cell: ({ row, getValue }) => {
            const v = getValue();
            if (v === null) return cell('—');
            return <Badge variant={v >= 90 ? 'success' : v >= 70 ? 'warning' : 'destructive'}>{v}%</Badge>;
        } },
    ];
    const priorityColumns = [
        { accessorKey: 'priority', header: 'Priority', cell: ({ getValue }) =>
            <Badge variant={getValue() === 'stat' ? 'destructive' : getValue() === 'urgent' ? 'warning' : 'secondary'}>{getValue()}</Badge> },
        { accessorKey: 'items', header: 'Items', cell: ({ getValue }) => num(getValue()) },
        { accessorKey: 'avg_tat_h', header: 'Avg TAT', cell: ({ getValue }) => hrs(getValue()) },
    ];
    const backlogColumns = [
        { accessorKey: 'bucket', header: 'Age', cell: ({ getValue }) => <span className="text-xs font-medium">{getValue()}</span> },
        { accessorKey: 'items', header: 'Items waiting', cell: ({ getValue }) => getValue() > 0
            ? <Badge variant={getValue() > 5 ? 'destructive' : 'warning'}>{formatNumber(getValue())}</Badge> : num(getValue()) },
    ];
    const dayColumns = [
        { accessorKey: 'date', header: 'Date', cell: ({ getValue }) => <span className="text-xs">{formatDate(getValue())}</span> },
        { accessorKey: 'items', header: 'Items', cell: ({ getValue }) => num(getValue()) },
    ];
    const rejectionColumns = [
        { accessorKey: 'reason', header: 'Reason', cell: ({ getValue }) => cell(getValue()) },
        { accessorKey: 'count', header: 'Samples', cell: ({ getValue }) => num(getValue()) },
    ];

    return (
        <AppLayout
            title="Lab workload & turnaround"
            description="B14.6 — volume, pipeline funnel, staged and end-to-end TAT, SLA compliance, and the live backlog."
            breadcrumbs={[{ label: 'Reports', href: url('reports') }, { label: 'Lab workload & TAT' }]}
        >
            <ReportToolbar
                route="reports/lab-workload"
                filters={filters}
                export={{ cap: 'B14.6.export', url: 'reports/lab-workload-export' }}
            />

            <div className="mb-4 grid grid-cols-2 gap-4 lg:grid-cols-6">
                <StatCard title="Items ordered" value={formatNumber(s.items)} icon={FlaskConical} />
                <StatCard title="Verified" value={formatNumber(s.completed)} icon={CheckCircle2} />
                <StatCard title="Backlog now" value={formatNumber(s.backlog_now)} icon={Hourglass} />
                <StatCard title="Avg end-to-end" value={s.avg_e2e_h === null ? '—' : `${s.avg_e2e_h} h`} icon={Activity} />
                <StatCard title="Within target" value={s.pct_on_target === null ? '—' : `${s.pct_on_target}%`} icon={Target} />
                <StatCard title="Rejection rate" value={`${s.rejection_rate}%`} icon={AlertTriangle} />
            </div>

            <div className="mb-4 grid grid-cols-1 gap-4 lg:grid-cols-2">
                <Section title="Pipeline funnel" description="Current status of the window's items.">
                    <DataTable columns={funnelColumns} data={report.funnel} pageSize={10}
                        empty={<EmptyState icon={FlaskConical} title="No lab orders" description="Nothing ordered in this window." />} />
                </Section>
                <Section title="TAT by stage" description="Minutes between pipeline timestamps — avg / median / P90 in hours.">
                    <DataTable columns={stageColumns} data={report.stages} pageSize={10}
                        empty={<EmptyState icon={Activity} title="No TAT data" description="No pipeline timestamps in this window." />} />
                </Section>
            </div>

            <div className="mb-4">
                <Section title="SLA by test" description="Top 15 tests by volume — end-to-end TAT vs the configured turnaround target.">
                    <DataTable columns={testColumns} data={report.byTest} pageSize={15}
                        empty={<EmptyState icon={FlaskConical} title="No results" description="No validated results in this window." />} />
                </Section>
            </div>

            <div className="mb-4 grid grid-cols-1 gap-4 lg:grid-cols-3">
                <Section title="By section" description="Volume and TAT per lab discipline.">
                    <DataTable columns={sectionColumns} data={report.bySection} pageSize={10}
                        empty={<EmptyState icon={FlaskConical} title="None" description="No items in this window." />} />
                </Section>
                <Section title="By priority" description="STAT TAT is the audit-sensitive number.">
                    <DataTable columns={priorityColumns} data={report.byPriority} pageSize={10}
                        empty={<EmptyState icon={FlaskConical} title="None" description="No items in this window." />} />
                </Section>
                <Section title="Backlog aging" description="Unverified items RIGHT NOW, by how long they've waited — not window-bound.">
                    <DataTable columns={backlogColumns} data={report.backlog} pageSize={10}
                        empty={<EmptyState icon={Hourglass} title="Clear" description="No unverified items waiting." />} />
                </Section>
            </div>

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div className="lg:col-span-2">
                    <Section title="Daily volume" description="Items ordered per day.">
                        <DataTable columns={dayColumns} data={report.byDay} pageSize={15}
                            empty={<EmptyState icon={FlaskConical} title="No orders" description="Nothing ordered in this window." />} />
                    </Section>
                </div>
                <div>
                    <Section title="Sample rejections" description="Quality signal — rejected samples by reason.">
                        <DataTable columns={rejectionColumns} data={report.rejections} pageSize={10}
                            empty={<EmptyState icon={CheckCircle2} title="No rejections" description="No rejected samples in this window." />} />
                    </Section>
                    <div className="mt-4">
                        <Section title="Send-outs" description="External referrals in-window.">
                            <div className="flex gap-4 text-sm">
                                <span>Sent: <strong>{formatNumber(report.referrals.sent)}</strong></span>
                                <span>Back: <strong>{formatNumber(report.referrals.received)}</strong></span>
                                <span>Cancelled: <strong>{formatNumber(report.referrals.cancelled)}</strong></span>
                            </div>
                        </Section>
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
