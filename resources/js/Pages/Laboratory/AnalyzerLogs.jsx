import { useState } from 'react';
import { router } from '@inertiajs/react';
import {
    ArrowDownToLine,
    ArrowUpFromLine,
    Cable,
    Eye,
    RefreshCw,
    TriangleAlert,
} from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { DateRangePicker } from '@/src/components/ui/inputs';
import {
    Dialog, DialogContent, DialogDescription,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs/dialog';
import { usePermissions } from '@/src/hooks/use-permissions';
import { url } from '@/src/lib/url';


const STATUS_VARIANT = {
    received: 'outline', mapped: 'success', applied: 'success',
    error: 'destructive', sent: 'outline', acknowledged: 'success',
};


/** B6.10 — analyzer interface traffic, read-only. Rows land here via
 *  the V-13 ingest; this page filters by direction/analyzer/status
 *  and drills into the raw frame for forensics. Inbound rows still
 *  `received` are unmapped — they want attention. */
export default function AnalyzerLogs({ messages, filters, analyzerOptions, stats }) {
    const { can } = usePermissions();

    const [viewing, setViewing] = useState(null);

    const reprocess = (id) => router.post(
        url(`laboratory/analyzer-messages/${id}/reprocess`), {},
        { preserveScroll: true });

    const applyFilter = (key, value) => router.get(
        url('laboratory/analyzer-logs'),
        { ...filters, [key]: value || undefined },
        { preserveState: true, preserveScroll: true });



    const columns = [
        {
            accessorKey: 'occurred_at',
            header: 'At',
            cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}</span>,
        },
        {
            accessorKey: 'analyzer',
            header: 'Analyzer',
            cell: ({ getValue }) => <span className="font-medium">{getValue()}</span>,
        },
        {
            accessorKey: 'direction',
            header: 'Dir',
            cell: ({ getValue }) => getValue() === 'inbound' ? (
                <Badge variant="outline"><ArrowDownToLine className="mr-1 h-3 w-3" />IN</Badge>
            ) : (
                <Badge variant="outline"><ArrowUpFromLine className="mr-1 h-3 w-3" />OUT</Badge>
            ),
        },
        {
            accessorKey: 'message_type',
            header: 'Type',
            cell: ({ getValue }) => <span className="text-xs">{getValue() ?? '—'}</span>,
        },
        {
            accessorKey: 'status',
            header: 'Status',
            cell: ({ getValue, row }) => (
                <div className="flex items-center gap-1">
                    <Badge variant={STATUS_VARIANT[getValue()] ?? 'outline'}>{getValue()}</Badge>
                    {row.original.error_detail && (
                        <TriangleAlert className="h-3.5 w-3.5 text-red-600" />
                    )}
                </div>
            ),
        },
        {
            accessorKey: 'external_ref',
            header: 'Ref',
            cell: ({ getValue }) => <span className="font-mono text-xs">{getValue() ?? '—'}</span>,
        },
        {
            accessorKey: 'summary',
            header: 'Summary',
            cell: ({ getValue }) => (
                <span className="block max-w-[280px] truncate text-xs text-muted-foreground">
                    {getValue() ?? '—'}
                </span>
            ),
        },
        {
            id: 'actions',
            header: '',
            cell: ({ row }) => (
                <div className="flex justify-end gap-1">
                    <Button size="sm" variant="outline" onClick={() => setViewing(row.original)}>
                        <Eye className="h-4 w-4" /> Frame
                    </Button>
                    {can('B6.10.edit') && row.original.direction === 'inbound'
                        && ['received', 'error'].includes(row.original.status) && (
                        <Button size="sm" variant="outline" title="Re-run the mapping pipeline"
                            onClick={() => reprocess(row.original.id)}>
                            <RefreshCw className="h-4 w-4" />
                        </Button>
                    )}
                </div>
            ),
        },
    ];

    return (
        <AppLayout
            title="Analyzer interface logs"
            description="Machine traffic — every frame in or out of the bench analyzers, V-13."
            breadcrumbs={[{ label: 'Laboratory' }, { label: 'Analyzer Logs' }]}
        >



            <div className="mb-4 grid grid-cols-2 gap-4 md:grid-cols-4">
                <StatCard title="Messages today" value={stats.today} icon={Cable} />
                <StatCard title="Errors (all time)" value={stats.errors} icon={TriangleAlert} />
                <StatCard title="Unmapped inbound" value={stats.unmapped} icon={ArrowDownToLine} />
            </div>

            <div className="mb-4 flex flex-wrap items-center gap-2">
                <SearchableSelect value={filters.direction ?? ''} onChange={(v) => applyFilter('direction', v)}
                    placeholder="All directions" options={[['inbound', 'Inbound'], ['outbound', 'Outbound']]}
                    className="w-40 bg-white" />
                <SearchableSelect value={filters.status ?? ''} onChange={(v) => applyFilter('status', v)}
                    placeholder="All statuses" options={['received', 'mapped', 'applied', 'error', 'sent', 'acknowledged']}
                    className="w-40 bg-white" />
                <SearchableSelect value={filters.analyzer ?? ''} onChange={(v) => applyFilter('analyzer', v)}
                    placeholder="All analyzers" options={analyzerOptions}
                    className="w-40 bg-white" />
                <DateRangePicker className="w-72" value={{ from: filters.from ?? '', to: filters.to ?? '' }}
                    onChange={(r) => router.get(url('laboratory/analyzer-logs'),
                        { ...filters, from: r.from || undefined, to: r.to || undefined },
                        { preserveState: true, preserveScroll: true })} />
            </div>

            <Section title={`Traffic (${messages.length})`}>
                {messages.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No analyzer traffic yet — rows land here when the interface ingests frames.
                    </p>
                ) : (
                    <DataTable columns={columns} data={messages} pageSize={20}
                        searchPlaceholder="Search analyzer, ref or summary…" />
                )}
            </Section>

            <Dialog open={!!viewing} onOpenChange={(v) => !v && setViewing(null)}>
                <DialogContent className="max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>{viewing?.analyzer} — {viewing?.direction} {viewing?.message_type}</DialogTitle>
                        <DialogDescription>
                            {viewing?.occurred_at} · status {viewing?.status}
                            {viewing?.external_ref ? ` · ref ${viewing.external_ref}` : ''}
                        </DialogDescription>
                    </DialogHeader>
                    {viewing?.error_detail && (
                        <div className="rounded border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800">
                            {viewing.error_detail}
                        </div>
                    )}
                    {viewing?.summary && <p className="text-sm">{viewing.summary}</p>}
                    <pre className="max-h-80 overflow-auto rounded bg-muted/40 p-3 text-xs">
                        {viewing?.payload ?? '(no raw frame stored)'}
                    </pre>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
