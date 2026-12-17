import { useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import {
    ArrowDownToLine,
    ArrowUpFromLine,
    Cable,
    Eye,
    TriangleAlert,
} from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import {
    Dialog, DialogContent, DialogDescription,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs/dialog';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const STATUS_VARIANT = {
    received: 'outline', mapped: 'success', applied: 'success',
    error: 'destructive', sent: 'outline', acknowledged: 'success',
};

function Section({ title, children, className }) {
    return (
        <section className={cn('rounded-lg border bg-white p-6 shadow-sm', className)}>
            <h2 className="mb-4 text-sm font-semibold">{title}</h2>
            {children}
        </section>
    );
}

/** B6.10 — analyzer interface traffic, read-only. Rows land here via
 *  the V-13 ingest; this page filters by direction/analyzer/status
 *  and drills into the raw frame for forensics. Inbound rows still
 *  `received` are unmapped — they want attention. */
export default function AnalyzerLogs({ messages, filters, analyzerOptions, stats }) {
    const { flash, errors } = usePage().props;
    const errorText = Object.values(errors ?? {}).flat().join('');
    const [viewing, setViewing] = useState(null);

    const applyFilter = (key, value) => router.get(
        url('laboratory/analyzer-logs'),
        { ...filters, [key]: value || undefined },
        { preserveState: true, preserveScroll: true });

    const selectClass = 'h-9 rounded-md border border-input bg-white px-3 text-sm shadow-sm';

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
                <div className="flex justify-end">
                    <Button size="sm" variant="outline" onClick={() => setViewing(row.original)}>
                        <Eye className="h-4 w-4" /> Frame
                    </Button>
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
            {flash?.success && (
                <div className="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                    {flash.success}
                </div>
            )}
            {errorText && (
                <div className="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                    {errorText}
                </div>
            )}

            <div className="mb-4 grid grid-cols-2 gap-4 md:grid-cols-4">
                <StatCard title="Messages today" value={stats.today} icon={Cable} />
                <StatCard title="Errors (all time)" value={stats.errors} icon={TriangleAlert} />
                <StatCard title="Unmapped inbound" value={stats.unmapped} icon={ArrowDownToLine} />
            </div>

            <div className="mb-4 flex flex-wrap items-center gap-2">
                <select value={filters.direction ?? ''} onChange={(e) => applyFilter('direction', e.target.value)} className={selectClass}>
                    <option value="">All directions</option>
                    <option value="inbound">Inbound</option>
                    <option value="outbound">Outbound</option>
                </select>
                <select value={filters.status ?? ''} onChange={(e) => applyFilter('status', e.target.value)} className={selectClass}>
                    <option value="">All statuses</option>
                    {['received', 'mapped', 'applied', 'error', 'sent', 'acknowledged'].map((s) => (
                        <option key={s} value={s}>{s}</option>
                    ))}
                </select>
                <select value={filters.analyzer ?? ''} onChange={(e) => applyFilter('analyzer', e.target.value)} className={selectClass}>
                    <option value="">All analyzers</option>
                    {analyzerOptions.map((a) => <option key={a} value={a}>{a}</option>)}
                </select>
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
