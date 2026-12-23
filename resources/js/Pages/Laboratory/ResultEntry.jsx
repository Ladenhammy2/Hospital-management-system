import { useMemo, useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import {
    FileEdit,
    FlaskConical,
    Lock,
    PenLine,
    Send,
    ShieldAlert,
    Timer,
} from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { DateRangePicker } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDate } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

import BreakGlassDialog from './partials/BreakGlassDialog';

const PRIORITY_VARIANT = { stat: 'destructive', urgent: 'warning', routine: 'outline' };


/** B6.5 — the result entry bench: every received sample waiting for
 *  numbers, plus the tech's own preliminary drafts (only the author
 *  re-opens a draft — record-ownership). Stat work floats first. */
export default function ResultEntry({ queue, recentReleased, stats, filters }) {
    const { auth } = usePage().props;
    const { can } = usePermissions();


    const [glassTarget, setGlassTarget] = useState(null);

    // The range scopes the released feed only — the entry queue is
    // live state, not a dated list.
    const apply = (over = {}) => router.get(url('laboratory/results'), {
        from: 'from' in over ? (over.from || undefined) : (filters?.from || undefined),
        to: 'to' in over ? (over.to || undefined) : (filters?.to || undefined),
    }, { preserveState: true, preserveScroll: true });

    const ranged = Boolean(filters?.from || filters?.to);
    const rangeLabel = filters?.from === filters?.to
        ? formatDate(filters?.from)
        : `${formatDate(filters?.from)} → ${formatDate(filters?.to)}`;


    const columns = useMemo(() => [
        {
            accessorKey: 'patient',
            header: 'Patient',
            cell: ({ row }) => {
                const p = row.original.patient;
                return p ? (
                    <div className="flex flex-col">
                        <span className="font-medium">{p.name}</span>
                        <span className="text-xs text-muted-foreground">
                            {p.mrn}{p.sex ? ` · ${p.sex}` : ''}{p.age ? ` · ${p.age}` : ''}
                        </span>
                    </div>
                ) : '—';
            },
        },
        {
            accessorKey: 'test',
            header: 'Test',
            cell: ({ row }) => (
                <div className="flex flex-col">
                    <span className="flex items-center gap-1 font-medium">
                        {row.original.test}
                        {row.original.restricted && <Lock className="h-3 w-3 text-muted-foreground" />}
                    </span>
                    <span className="text-xs text-muted-foreground">
                        {row.original.code ? `${row.original.code} · ` : ''}{row.original.section} · {row.original.parameter_count} parameter(s)
                    </span>
                </div>
            ),
        },
        {
            accessorKey: 'priority',
            header: 'Priority',
            cell: ({ getValue }) => (
                <Badge variant={PRIORITY_VARIANT[getValue()] ?? 'outline'}>{getValue().toUpperCase()}</Badge>
            ),
        },
        {
            accessorKey: 'accession',
            header: 'Sample',
            cell: ({ row }) => (
                <div className="flex flex-col text-xs">
                    <span className="font-mono">{row.original.accession ?? '—'}</span>
                    <span className="text-muted-foreground">received {row.original.received_at ?? '—'}</span>
                </div>
            ),
        },
        {
            accessorKey: 'draft',
            header: 'Draft',
            cell: ({ getValue }) => {
                const d = getValue();
                return d ? (
                    <div className="flex flex-col gap-0.5">
                        <Badge variant="warning" className="w-fit">
                            <FileEdit className="mr-1 h-3 w-3" />draft v{d.version}
                        </Badge>
                        <span className="text-[10px] text-muted-foreground">
                            {d.values_filled} value(s) · {d.entered_by} · {d.entered_at}
                        </span>
                    </div>
                ) : <span className="text-xs text-muted-foreground">—</span>;
            },
        },
        {
            id: 'actions',
            header: '',
            cell: ({ row }) => {
                const i = row.original;
                const isOwnDraft = i.draft && i.draft.entered_by === auth?.user?.name;
                // S-9/S-10 — without the full restricted gate (B6.R +
                // care relationship) the write path never opens;
                // break-glass is the only door, and it is read-only.
                if (i.masked) {
                    return (
                        <div className="flex justify-end">
                            <Button size="sm" variant="outline" onClick={() => setGlassTarget(i)}>
                                <ShieldAlert className="h-4 w-4" /> Break-glass
                            </Button>
                        </div>
                    );
                }
                return (
                    <div className="flex justify-end">
                        {can('B6.5.create') && (i.draft ? isOwnDraft : true) ? (
                            <Button size="sm" asChild>
                                <Link href={url(`laboratory/results/items/${i.id}/enter`)}>
                                    <PenLine className="h-4 w-4" />
                                    {i.draft ? 'Continue draft' : 'Enter result'}
                                </Link>
                            </Button>
                        ) : i.draft ? (
                            <span className="text-xs text-muted-foreground">draft held by {i.draft.entered_by}</span>
                        ) : null}
                    </div>
                );
            },
        },
    ], [can, auth]);

    return (
        <AppLayout
            title="Result entry"
            description={`${formatDate(new Date())} — ${stats.awaiting} awaiting entry · ${stats.drafts} draft(s) in progress.`}
            breadcrumbs={[{ label: 'Laboratory' }, { label: 'Result Entry' }]}
        >



            <div className="mb-4 grid grid-cols-2 gap-4 md:grid-cols-4">
                <StatCard title="Awaiting entry" value={stats.awaiting} icon={FlaskConical} />
                <StatCard title="Drafts in progress" value={stats.drafts} icon={FileEdit} />
                <StatCard title="Released today" value={stats.released_today} icon={Send} />
            </div>

            <Section title={`Awaiting result entry (${queue.length})`}>
                {queue.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        Nothing at the bench — received samples will land here.
                    </p>
                ) : (
                    <DataTable columns={columns} data={queue} pageSize={15}
                        searchPlaceholder="Search patient or test…" />
                )}
            </Section>

            <Section title={ranged ? `Recently released — ${rangeLabel}` : 'Recently released'} className="mt-6"
                actions={(
                    <DateRangePicker className="w-72"
                        value={{ from: filters?.from ?? '', to: filters?.to ?? '' }}
                        onChange={(r) => apply({ from: r.from, to: r.to })} />
                )}>
                {recentReleased.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {ranged ? 'No results released in this window.' : 'No results released yet.'}
                    </p>
                ) : (
                    <div className="space-y-1.5">
                        {recentReleased.map((r) => (
                            <div key={r.id} className="flex items-center justify-between rounded border px-3 py-2 text-sm">
                                <div>
                                    <span className="font-medium">{r.patient}</span>
                                    <span className="text-muted-foreground"> · {r.test}</span>
                                    {r.flagged > 0 && (
                                        <Badge variant="warning" className="ml-2 text-[10px]">
                                            {r.flagged} flagged
                                        </Badge>
                                    )}
                                </div>
                                <div className="flex items-center gap-3 text-xs text-muted-foreground">
                                    <span><Timer className="mr-1 inline h-3 w-3" />{r.released_at} · {r.released_by}</span>
                                    <Button size="sm" variant="outline" asChild>
                                        <Link href={url(`laboratory/results/${r.id}/print`)}>Report</Link>
                                    </Button>
                                </div>
                            </div>
                        ))}
                    </div>
                )}
            </Section>

            <BreakGlassDialog
                open={!!glassTarget}
                onOpenChange={() => setGlassTarget(null)}
                target="item"
                id={glassTarget?.id}
                what={`${glassTarget?.patient?.name} · ${glassTarget?.accession ?? 'restricted order'}`}
                onGranted={() => router.visit(url(`laboratory/results/items/${glassTarget.id}/enter`))}
            />
        </AppLayout>
    );
}
