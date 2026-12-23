import { useMemo, useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import {
    CheckCheck,
    FileEdit,
    Lock,
    ShieldAlert,
    ShieldCheck,
    Stamp,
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
const FLAG_TEXT = { low: 'text-amber-700', high: 'text-amber-700', critical_low: 'text-red-700', critical_high: 'text-red-700' };


/** B6.6 — the validation queue: every preliminary result waits for a
 *  signature that is NOT the entrant's (SoD). Your own drafts show
 *  greyed-out — the service refuses them too. Verified results carry
 *  an Amend action that writes a new version (C-5). */
export default function Validation({ pending, verified, stats, filters }) {
    const { auth } = usePage().props;
    const { can } = usePermissions();


    const myId = auth?.user?.id;

    // The range scopes the verified lane only — the pending queue is
    // live state, not a dated list.
    const apply = (over = {}) => router.get(url('laboratory/validation'), {
        from: 'from' in over ? (over.from || undefined) : (filters?.from || undefined),
        to: 'to' in over ? (over.to || undefined) : (filters?.to || undefined),
    }, { preserveState: true, preserveScroll: true });

    const ranged = Boolean(filters?.from || filters?.to);
    const rangeLabel = filters?.from === filters?.to
        ? formatDate(filters?.from)
        : `${formatDate(filters?.from)} → ${formatDate(filters?.to)}`;

    // {kind:'item'|'result', id, dest} — the S-10 dialog and where it leads.
    const [glass, setGlass] = useState(null);

    const pendingColumns = useMemo(() => [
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
                        {row.original.version > 1 && (
                            <span className="ml-1 text-xs text-amber-700">v{row.original.version} (amendment)</span>
                        )}
                    </span>
                    <span className="text-xs text-muted-foreground">
                        {row.original.code ? `${row.original.code} · ` : ''}{row.original.values_count} value(s)
                    </span>
                </div>
            ),
        },
        {
            accessorKey: 'flagged',
            header: 'Flags',
            cell: ({ getValue, row }) => (
                <div className="flex max-w-[220px] flex-wrap gap-1">
                    {row.original.critical && (
                        <Badge variant="destructive" className="text-[10px]">
                            <TriangleAlert className="mr-0.5 h-3 w-3" />CRITICAL
                        </Badge>
                    )}
                    {getValue().map((f) => (
                        <span key={f} className="text-[10px] font-medium text-amber-700">{f}</span>
                    ))}
                    {getValue().length === 0 && <span className="text-xs text-muted-foreground">all normal</span>}
                </div>
            ),
        },
        {
            accessorKey: 'entered_by',
            header: 'Entered by',
            cell: ({ row }) => (
                <span className="text-xs text-muted-foreground">
                    {row.original.entered_by} · {row.original.entered_at}
                </span>
            ),
        },
        {
            id: 'actions',
            header: '',
            cell: ({ row }) => {
                const r = row.original;
                const ownEntry = r.entered_by_id === myId;
                const sodBlocked = ownEntry && !can('B6.6S.approve');
                // S-9 — a restricted result can't even be READ without
                // B6.R + a care relationship; verify stays refused too.
                if (r.masked) {
                    return (
                        <div className="flex justify-end">
                            <Button size="sm" variant="outline"
                                onClick={() => setGlass({ kind: 'item', id: r.item_id, dest: 'enter' })}>
                                <ShieldAlert className="h-4 w-4" /> Break-glass
                            </Button>
                        </div>
                    );
                }
                return (
                    <div className="flex justify-end gap-1.5">
                        {can('B6.6.approve') && (
                            <Button
                                size="sm"
                                disabled={sodBlocked}
                                title={sodBlocked
                                    ? 'SoD — a second person must validate your entry'
                                    : ownEntry
                                        ? 'Validate this result (self-validation permitted)'
                                        : 'Validate this result'}
                                onClick={() => router.post(
                                    url(`laboratory/results/${r.id}/verify`), {}, { preserveScroll: true })}
                            >
                                <Stamp className="h-4 w-4" />
                                {sodBlocked ? 'Awaiting 2nd signature' : 'Verify'}
                            </Button>
                        )}
                        {ownEntry && (
                            <Button size="sm" variant="ghost" asChild title="Re-open your draft in Result Entry">
                                <Link href={url('laboratory/results')}>
                                    <FileEdit className="h-4 w-4" />
                                </Link>
                            </Button>
                        )}
                    </div>
                );
            },
        },
    ], [can, myId]);

    const verifiedColumns = useMemo(() => [
        {
            accessorKey: 'patient', header: 'Patient',
            cell: ({ row }) => row.original.patient?.name ?? '—',
        },
        {
            accessorKey: 'test', header: 'Test',
            cell: ({ row }) => (
                <span className="flex items-center gap-1 font-medium">
                    {row.original.test}
                    {row.original.restricted && <Lock className="h-3 w-3 text-muted-foreground" />}
                    {row.original.version > 1 && <span className="ml-1 text-xs text-amber-700">v{row.original.version}</span>}
                </span>
            ),
        },
        {
            accessorKey: 'flagged', header: 'Flags',
            cell: ({ getValue, row }) => row.original.critical
                ? <Badge variant="destructive" className="text-[10px]">CRITICAL</Badge>
                : (getValue().length ? <span className="text-xs text-amber-700">{getValue().length} flagged</span>
                    : <span className="text-xs text-muted-foreground">normal</span>),
        },
        {
            accessorKey: 'released_at', header: 'Released',
            cell: ({ getValue }) => getValue()
                ? <Badge variant="success" className="text-[10px]">{getValue()}</Badge>
                : <span className="text-xs text-muted-foreground">not yet</span>,
        },
        {
            id: 'actions', header: '',
            cell: ({ row }) => {
                const r = row.original;
                const locked = r.masked;
                return (
                <div className="flex justify-end gap-1.5">
                    {locked ? (
                        <Button size="sm" variant="outline"
                            onClick={() => setGlass({ kind: 'result', id: r.id, dest: 'amend' })}>
                            <ShieldAlert className="h-4 w-4" /> Break-glass
                        </Button>
                    ) : can('B6.6.edit') && (
                        <Button size="sm" variant="outline" asChild>
                            <Link href={url(`laboratory/results/${r.id}/amend`)}>
                                <FileEdit className="h-4 w-4" /> Amend
                            </Link>
                        </Button>
                    )}
                    {can('B6.7.view') && r.released_at && (locked ? (
                        <Button size="sm" variant="outline"
                            onClick={() => setGlass({ kind: 'result', id: r.id, dest: 'print' })}>
                            Report
                        </Button>
                    ) : (
                        <Button size="sm" variant="outline" asChild>
                            <Link href={url(`laboratory/results/${r.id}/print`)}>Report</Link>
                        </Button>
                    ))}
                </div>
                );
            },
        },
    ], [can]);

    return (
        <AppLayout
            title="Result validation"
            description={`${formatDate(new Date())} — ${stats.pending} awaiting a second signature · ${stats.mine} entered by you.`}
            breadcrumbs={[{ label: 'Laboratory' }, { label: 'Validation' }]}
        >



            <div className="mb-4 grid grid-cols-2 gap-4 md:grid-cols-4">
                <StatCard title="Awaiting signature" value={stats.pending} icon={Stamp} />
                <StatCard title="Entered by you" value={stats.mine} icon={FileEdit} />
                <StatCard title="Verified today" value={stats.verified_today} icon={CheckCheck} />
            </div>

            <Section title={`Awaiting validation (${pending.length})`}>
                {pending.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        Queue is clear — nothing waiting for a signature.
                    </p>
                ) : (
                    <DataTable columns={pendingColumns} data={pending} pageSize={15}
                        searchPlaceholder="Search patient or test…" />
                )}
            </Section>

            <Section title={ranged ? `Verified — amendable — ${rangeLabel}` : 'Verified — amendable'} className="mt-6"
                actions={(
                    <DateRangePicker className="w-72"
                        value={{ from: filters?.from ?? '', to: filters?.to ?? '' }}
                        onChange={(r) => apply({ from: r.from, to: r.to })} />
                )}>
                {verified.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {ranged ? 'No validated results in this window.' : 'No validated results yet.'}
                    </p>
                ) : (
                    <DataTable columns={verifiedColumns} data={verified} pageSize={10}
                        searchPlaceholder="Search…" />
                )}
            </Section>

            <div className="mt-4 flex items-start gap-2 rounded-lg border border-teal-200 bg-teal-50 px-4 py-3 text-xs text-teal-800">
                <ShieldCheck className="mt-0.5 h-4 w-4 shrink-0" />
                <span>
                    Separation of duty: the person who entered a result cannot validate it — a second
                    signature is required. Corrections after validation are amendments: a new version
                    with a recorded reason; the original is never overwritten (C-5).
                </span>
            </div>

            <BreakGlassDialog
                open={!!glass}
                onOpenChange={() => setGlass(null)}
                target={glass?.kind}
                id={glass?.id}
                what="restricted lab result"
                onGranted={() => {
                    if (glass?.dest === 'enter') {
                        router.visit(url(`laboratory/results/items/${glass.id}/enter`));
                    } else if (glass?.dest === 'print') {
                        router.visit(url(`laboratory/results/${glass.id}/print`));
                    } else {
                        router.visit(url(`laboratory/results/${glass.id}/amend`));
                    }
                }}
            />
        </AppLayout>
    );
}
