import { useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import {
    FileText,
    Lock,
    Send,
    ShieldAlert,
    TriangleAlert,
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


/** B6.7 — the release gate (C-6): validated results sit here until a
 *  releaser stamps them — only then are they chart-visible and
 *  printable. The released lane is the print shelf. */
export default function Reports({ releasable, released, stats, filters }) {
        const { can } = usePermissions();



    const [glassTarget, setGlassTarget] = useState(null);

    // The range scopes the released shelf only — the release queue is
    // live state, not a dated list.
    const apply = (over = {}) => router.get(url('laboratory/reports'), {
        from: 'from' in over ? (over.from || undefined) : (filters?.from || undefined),
        to: 'to' in over ? (over.to || undefined) : (filters?.to || undefined),
    }, { preserveState: true, preserveScroll: true });

    const ranged = Boolean(filters?.from || filters?.to);
    const rangeLabel = filters?.from === filters?.to
        ? formatDate(filters?.from)
        : `${formatDate(filters?.from)} → ${formatDate(filters?.to)}`;

    const baseColumns = (withRelease) => [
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
                    <span className="font-medium">
                        {row.original.test}
                        {row.original.version > 1 && (
                            <span className="ml-1 text-xs text-amber-700">v{row.original.version}</span>
                        )}
                        {row.original.restricted && (
                            <Lock className="ml-1 inline h-3 w-3 text-muted-foreground" />
                        )}
                    </span>
                    <span className="text-xs text-muted-foreground">{row.original.code}</span>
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
            accessorKey: 'flagged',
            header: 'Flags',
            cell: ({ getValue, row }) => (
                <div className="flex items-center gap-1">
                    {row.original.critical && (
                        <Badge variant="destructive" className="text-[10px]">
                            <TriangleAlert className="mr-0.5 h-3 w-3" />CRIT
                        </Badge>
                    )}
                    {getValue() > 0
                        ? <span className="text-xs font-medium text-amber-700">{getValue()} flagged</span>
                        : <span className="text-xs text-muted-foreground">all normal</span>}
                </div>
            ),
        },
        {
            accessorKey: 'validated_at',
            header: 'Validated',
            cell: ({ row }) => (
                <span className="text-xs text-muted-foreground">
                    {row.original.validated_by} · {row.original.validated_at}
                </span>
            ),
        },
        ...(withRelease ? [{
            accessorKey: 'released_at',
            header: 'Released',
            cell: ({ row }) => (
                <span className="text-xs text-muted-foreground">
                    {row.original.released_by} · {row.original.released_at}
                </span>
            ),
        }] : []),
        {
            id: 'actions',
            header: '',
            cell: ({ row }) => {
                const r = row.original;
                const locked = r.masked;
                return (
                    <div className="flex justify-end gap-1.5">
                        {withRelease && can('B6.7.view') && (locked ? (
                            <Button size="sm" variant="outline" onClick={() => setGlassTarget(r)}>
                                <ShieldAlert className="h-4 w-4" /> Break-glass
                            </Button>
                        ) : (
                            <Button size="sm" variant="outline" asChild>
                                <Link href={url(`laboratory/results/${r.id}/print`)}>
                                    <FileText className="h-4 w-4" /> Report
                                </Link>
                            </Button>
                        ))}
                        {!withRelease && can('B6.7.edit') && (locked ? (
                            <span className="text-xs text-muted-foreground"
                                title="Restricted results release only under the restricted-data permission">
                                B6.R required
                            </span>
                        ) : (
                            <Button size="sm" onClick={() => router.post(
                                url(`laboratory/results/${r.id}/release`), {}, { preserveScroll: true })}>
                                <Send className="h-4 w-4" /> Release
                            </Button>
                        ))}
                    </div>
                );
            },
        },
    ];

    const releasableColumns = useMemo(() => baseColumns(false), [can]);
    const releasedColumns = useMemo(() => baseColumns(true), [can]);

    return (
        <AppLayout
            title="Result reports"
            description={`${formatDate(new Date())} — ${stats.releasable} awaiting release · ${stats.released_today} released today.`}
            breadcrumbs={[{ label: 'Laboratory' }, { label: 'Result Reports' }]}
        >



            <div className="mb-4 grid grid-cols-2 gap-4 md:grid-cols-4">
                <StatCard title="Awaiting release" value={stats.releasable} icon={Send} />
                <StatCard title="Released today" value={stats.released_today} icon={FileText} />
            </div>

            <Section title={`Awaiting release (${releasable.length})`}>
                {releasable.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        Nothing behind the gate — validated results land here.
                    </p>
                ) : (
                    <DataTable columns={releasableColumns} data={releasable} pageSize={15}
                        searchPlaceholder="Search patient or test…" />
                )}
            </Section>

            <Section title={ranged ? `Released — ${rangeLabel}` : 'Released — printable'} className="mt-6"
                actions={(
                    <DateRangePicker className="w-72"
                        value={{ from: filters?.from ?? '', to: filters?.to ?? '' }}
                        onChange={(r) => apply({ from: r.from, to: r.to })} />
                )}>
                {released.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {ranged ? 'No released reports in this window.' : 'No released reports yet.'}
                    </p>
                ) : (
                    <DataTable columns={releasedColumns} data={released} pageSize={10}
                        searchPlaceholder="Search…" />
                )}
            </Section>

            <BreakGlassDialog
                open={!!glassTarget}
                onOpenChange={() => setGlassTarget(null)}
                target="result"
                id={glassTarget?.id}
                what={`${glassTarget?.patient?.name} · restricted result`}
                onGranted={() => router.visit(url(`laboratory/results/${glassTarget.id}/print`))}
            />
        </AppLayout>
    );
}
