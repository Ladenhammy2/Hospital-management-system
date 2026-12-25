import { Activity, ArrowDownToLine, Ban, FileSearch, ShieldAlert, Users } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { EmptyState } from '@/src/components/ui/feedback';
import { ReportToolbar } from '@/src/components/reports';
import { formatDateTime, formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { Link } from '@inertiajs/react';

const cell = (v) => <span className="text-xs">{v ?? '—'}</span>;
const num = (v) => <span className="text-xs">{formatNumber(v)}</span>;

const ACTION_BADGE = {
    denied: 'destructive', void: 'destructive', delete: 'destructive',
    export: 'secondary', view: 'secondary', read: 'secondary',
    create: 'success', update: 'default', approve: 'success',
};

/** B14.12 — Audit consolidation: aggregated reporting over the
 *  append-only audit_entries trail. The denied-attempt and export
 *  registers are the security signals (RBAC rule 6 / S-16); raw row
 *  browsing and hash-chain verify stay on the A1.7 audit trail —
 *  linked below. */
export default function AuditReports({ filters, report }) {
    const s = report.summary;

    const registerColumns = [
        { accessorKey: 'at', header: 'At', cell: ({ getValue }) => <span className="text-xs">{formatDateTime(getValue())}</span> },
        { accessorKey: 'user', header: 'User', cell: ({ getValue }) => <span className="text-xs font-medium">{getValue()}</span> },
        { accessorKey: 'module', header: 'Module', cell: ({ getValue }) => cell(getValue()) },
        { accessorKey: 'page_key', header: 'Page', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}</span> },
        { accessorKey: 'record', header: 'Record', cell: ({ getValue }) => cell(getValue()) },
        { accessorKey: 'reason', header: 'Reason', cell: ({ getValue }) => cell(getValue()) },
        { accessorKey: 'ip', header: 'IP', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}</span> },
    ];
    const actionColumns = [
        { accessorKey: 'action', header: 'Action', cell: ({ getValue }) =>
            <Badge variant={ACTION_BADGE[getValue()] ?? 'default'}>{getValue()}</Badge> },
        { accessorKey: 'count', header: 'Count', cell: ({ getValue }) => num(getValue()) },
    ];
    const matrixColumns = [
        { accessorKey: 'module', header: 'Module', cell: ({ getValue }) => <span className="text-xs font-medium">{getValue()}</span> },
        ...report.actionCols.map((a) => ({
            accessorKey: `counts.${a}`, header: a,
            cell: ({ row }) => num(row.original.counts[a] || 0),
        })),
        { accessorKey: 'total', header: 'Total', cell: ({ getValue }) => <span className="text-xs font-medium">{formatNumber(getValue())}</span> },
    ];
    const userColumns = [
        { accessorKey: 'user', header: 'User', cell: ({ getValue }) => <span className="text-xs font-medium">{getValue()}</span> },
        { accessorKey: 'entries', header: 'Entries', cell: ({ getValue }) => num(getValue()) },
        { accessorKey: 'actions', header: 'Top actions', cell: ({ getValue }) => cell(getValue()) },
        { accessorKey: 'modules', header: 'Modules', cell: ({ getValue }) => num(getValue()) },
        { accessorKey: 'last_at', header: 'Last activity', cell: ({ getValue }) => <span className="text-xs">{formatDateTime(getValue())}</span> },
    ];
    const hotspotColumns = [
        { accessorKey: 'record', header: 'Record type', cell: ({ getValue }) => <span className="text-xs font-medium">{getValue()}</span> },
        { accessorKey: 'entries', header: 'Entries', cell: ({ getValue }) => num(getValue()) },
        { accessorKey: 'records', header: 'Distinct records', cell: ({ getValue }) => num(getValue()) },
    ];
    const dayColumns = [
        { accessorKey: 'date', header: 'Date', cell: ({ getValue }) => <span className="text-xs">{formatDateTime(getValue())}</span> },
        { accessorKey: 'entries', header: 'Entries', cell: ({ getValue }) => num(getValue()) },
    ];

    return (
        <AppLayout title="Audit reports">
            <ReportToolbar route="reports/audit" filters={filters}
                export={{ url: 'reports/audit-export', cap: 'B14.12.export' }} />

            <div className="mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-6">
                <StatCard title="Entries" value={formatNumber(s.entries)} icon={Activity} />
                <StatCard title="Users active" value={formatNumber(s.users)} icon={Users} />
                <StatCard title="Denied attempts" value={formatNumber(s.denied)} icon={Ban}
                    hint={s.denied > 0 ? 'review the register below' : 'none in window'} />
                <StatCard title="Exports" value={formatNumber(s.exports)} icon={ArrowDownToLine} />
                <StatCard title="Record changes" value={formatNumber(s.mutations)} icon={FileSearch} />
                <StatCard title="Pages touched" value={formatNumber(s.page_keys)} icon={ShieldAlert} />
            </div>

            <div className="mb-6 grid gap-4 lg:grid-cols-2">
                <Section title="By action" description="Entry counts per action type">
                    <DataTable columns={actionColumns} data={report.byAction} />
                </Section>
                <Section title="Module × action" description="The activity heatmap — modules as rows, actions as columns">
                    <DataTable columns={matrixColumns} data={report.matrix} />
                </Section>
            </div>

            <div className="mb-6 grid gap-4 lg:grid-cols-2">
                <Section title="Denied attempts" description="Blocked actions — the RBAC security signal (recent 200)">
                    {report.denied.length
                        ? <DataTable columns={registerColumns} data={report.denied} />
                        : <EmptyState title="No denied attempts" description="No blocked actions in this window." />}
                </Section>
                <Section title="Exports" description="Who exported what, when — the S-16 register (recent 200)">
                    {report.exports.length
                        ? <DataTable columns={registerColumns} data={report.exports} />
                        : <EmptyState title="No exports" description="No export actions in this window." />}
                </Section>
            </div>

            <div className="mb-6 grid gap-4 lg:grid-cols-2">
                <Section title="By user" description="Activity per account">
                    <DataTable columns={userColumns} data={report.byUser} />
                </Section>
                <Section title="Record hotspots" description="Most-touched record types — churn is a tamper/debug signal">
                    <DataTable columns={hotspotColumns} data={report.hotspots} />
                </Section>
            </div>

            <Section title="Entries by day">
                <DataTable columns={dayColumns} data={report.byDay} />
            </Section>

            <p className="mt-4 text-xs text-muted-foreground">
                Raw entry browsing and the hash-chain integrity check live on the{' '}
                <Link href={url('audit-trail')} className="font-medium text-[#0d6b58] hover:underline">audit trail (A1.7)</Link>.
                Registers show the most recent 200 rows in the window — narrow the range to focus.
            </p>
        </AppLayout>
    );
}
