import { useEffect } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import {
    BellRing,
    CheckCircle2,
    FileText,
    Hourglass,
    PhoneOff,
    Play,
    Stethoscope,
    UserRound,
} from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { PriorityBadge } from '@/src/components/scheduling';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/src/components/ui/tooltips';
import { useNotifications } from '@/src/hooks/use-notifications';
import { usePermissions } from '@/src/hooks/use-permissions';
import { DateRangePicker } from '@/src/components/ui/inputs';
import { formatDate } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const TYPE_VARIANTS = { appointment: 'secondary', walk_in: 'info', emergency: 'destructive' };


function ConsultCard({ token, tone, children }) {
    return (
        <div className={cn('rounded-lg border p-4', tone)}>
            <div className="flex items-start justify-between gap-2">
                <span className="font-mono text-xl font-bold">{token.label}</span>
                <span className="flex gap-1">
                    <PriorityBadge priority={token.priority} className="text-[10px]" />
                    <Badge variant={TYPE_VARIANTS[token.visit_type] ?? 'outline'} className="text-[10px]">
                        {String(token.visit_type ?? '').replace('_', ' ')}
                    </Badge>
                </span>
            </div>
            <div className="mt-1 text-sm font-medium">{token.patient?.name ?? '—'}</div>
            <div className="text-xs text-muted-foreground">
                {token.visit_number} · {token.patient?.mrn}
                {token.patient?.sex ? ` · ${token.patient.sex}` : ''}
                {token.patient?.age ? ` · ${token.patient.age}` : ''}
            </div>
            {token.complaint && (
                <div className="mt-1 text-xs italic text-muted-foreground">“{token.complaint}”</div>
            )}
            {token.triage_note && (
                <div className="mt-1 rounded bg-teal-50/70 px-2 py-1 text-xs text-teal-800">
                    Triage: {token.triage_note}
                </div>
            )}
            <div className="mt-1 text-xs text-muted-foreground">
                {token.called_at ? `called ${token.called_at}` : ''}
                {token.started_at ? ` · in since ${token.started_at}` : ''}
                {token.done_at ? ` · done ${token.done_at}` : ''}
            </div>
            {children && <div className="mt-3 flex flex-wrap gap-2">{children}</div>}
        </div>
    );
}

/** B5.1 — the doctor's worklist: the consultation-point lane seen
 *  from the chair. Clinical priority order (emergencies first), the
 *  mine/unassigned scope, and the one-click Start that opens the
 *  encounter and lands on the chart. */
export default function Worklist({ waiting, called, inService, noAnswer, seenToday, stats, scope, scopeCeiling, filters, hasProfile }) {
        const { can } = usePermissions();
    const notifications = useNotifications();

    useEffect(() => {
        if (!hasProfile && scope === 'mine') notifications.warning(
            "Your login isn't linked to a doctor profile — \"Mine\" shows only the unassigned pool. Link one under Doctors → Staff.");
    }, [hasProfile, scope]);

    const start = (t) =>
        router.post(url(`consultations/tokens/${t.id}/start`), {}, { preserveScroll: false });

    // Scope + date window travel together: 'from' in over = an
    // explicit picker change (clearing included → back to today).
    const apply = (over = {}) => router.get(url('consultations'), {
        scope: over.scope ?? scope,
        from: 'from' in over ? (over.from || undefined) : (filters?.from || undefined),
        to: 'to' in over ? (over.to || undefined) : (filters?.to || undefined),
    }, { preserveState: true, preserveScroll: true });

    const setScope = (s) => apply({ scope: s });

    const isToday = (filters?.from ?? '') !== '' && filters.from === filters.to
        && filters.from === new Date().toISOString().slice(0, 10);
    const rangeLabel = filters?.from === filters?.to
        ? formatDate(filters?.from)
        : `${formatDate(filters?.from)} → ${formatDate(filters?.to)}`;




    const waitingColumns = [
        {
            accessorKey: 'label',
            header: 'Token',
            cell: ({ getValue }) => <Badge variant="info" className="font-mono text-sm">{getValue()}</Badge>,
        },
        {
            accessorKey: 'patient',
            header: 'Patient',
            cell: ({ row }) => {
                const p = row.original.patient;
                if (!p) return '—';
                return (
                    <div className="flex flex-col">
                        {can('B1.3.view') ? (
                            <Link href={url(`patients/${p.id}`)} className="font-medium text-teal-700 hover:underline">
                                {p.name}
                            </Link>
                        ) : (
                            <span className="font-medium">{p.name}</span>
                        )}
                        <span className="text-xs text-muted-foreground">
                            {p.mrn}{p.sex ? ` · ${p.sex}` : ''}{p.age ? ` · ${p.age}` : ''}
                            {p.blood_group ? ` · ${p.blood_group}` : ''}
                        </span>
                        {p.allergy_count > 0 && (
                            <Badge variant="destructive" className="mt-0.5 w-fit text-[10px]">
                                ⚠ {p.allergy_count} allerg{p.allergy_count === 1 ? 'y' : 'ies'}
                            </Badge>
                        )}
                    </div>
                );
            },
        },
        {
            accessorKey: 'priority',
            header: 'Priority',
            cell: ({ getValue, row }) => (
                <div className="flex flex-col gap-0.5">
                    {getValue()
                        ? <PriorityBadge priority={getValue()} />
                        : <span className="text-xs text-muted-foreground">unassessed</span>}
                    {row.original.priority_note && (
                        <span className="text-[10px] italic text-muted-foreground">{row.original.priority_note}</span>
                    )}
                </div>
            ),
        },
        {
            accessorKey: 'complaint',
            header: 'Complaint',
            cell: ({ getValue }) => <span className="text-xs italic text-muted-foreground">{getValue() ?? '—'}</span>,
        },
        {
            accessorKey: 'triage_note',
            header: 'Triage note',
            cell: ({ getValue }) => <span className="text-xs text-teal-800">{getValue() ?? '—'}</span>,
        },
        {
            accessorKey: 'doctor',
            header: 'Doctor',
            cell: ({ getValue }) => getValue() ?? <span className="text-xs text-muted-foreground">Any available</span>,
        },
        { accessorKey: 'waited_min', header: 'Waiting', cell: ({ getValue }) => `${getValue()} min` },
        {
            id: 'actions',
            header: '',
            cell: ({ row }) => {
                const t = row.original;
                return can('B5.1.edit') ? (
                    <Tooltip delayDuration={0}>
                        <TooltipTrigger asChild>
                            <Button size="sm" onClick={() => start(t)}>
                                <Play className="h-4 w-4" /> Start
                            </Button>
                        </TooltipTrigger>
                        <TooltipContent>Call {t.label} in and open the chart — {t.patient?.name}</TooltipContent>
                    </Tooltip>
                ) : null;
            },
        },
    ];

    const seenColumns = [
        {
            accessorKey: 'label',
            header: 'Token',
            cell: ({ getValue }) => <Badge variant="outline" className="font-mono">{getValue()}</Badge>,
        },
        {
            accessorKey: 'patient',
            header: 'Patient',
            cell: ({ row }) => row.original.patient?.name ?? '—',
        },
        { accessorKey: 'visit_number', header: 'Visit' },
        { accessorKey: 'done_at', header: 'Finished' },
        {
            id: 'chart',
            header: '',
            cell: ({ row }) => can('B5.2.view') && (
                <Button size="sm" variant="ghost" asChild>
                    <Link href={url(`visits/${row.original.visit_id}/consult`)}>
                        <FileText className="h-4 w-4" /> Chart
                    </Link>
                </Button>
            ),
        },
    ];

    return (
        <AppLayout
            title="Doctor worklist"
            description={`${rangeLabel} — ${stats.waiting} waiting · ${stats.in_service} in consultation · ${stats.done} seen.`}
            breadcrumbs={[{ label: 'Consultations' }, { label: 'Worklist' }]}
        >



            <div className="mb-4 flex flex-wrap items-center justify-between gap-4">
                <div className="grid flex-1 grid-cols-2 gap-4 md:grid-cols-5">
                    <StatCard title="Waiting" value={stats.waiting} icon={Hourglass} />
                    <StatCard title="Called" value={stats.called} icon={BellRing} />
                    <StatCard title="In consultation" value={stats.in_service} icon={Stethoscope} />
                    <StatCard title="No answer" value={stats.no_answer} icon={PhoneOff} />
                    <StatCard title={isToday ? 'Seen today' : 'Seen'} value={stats.done} icon={CheckCircle2} />
                </div>
                <DateRangePicker className="w-72"
                    value={{ from: filters?.from ?? '', to: filters?.to ?? '' }}
                    onChange={(r) => apply({ from: r.from, to: r.to })} />
                <div className="flex items-center gap-1 rounded-lg border bg-white p-1 shadow-sm">
                    <Button
                        size="sm"
                        variant={scope === 'mine' ? 'default' : 'ghost'}
                        onClick={() => setScope('mine')}
                    >
                        <UserRound className="h-4 w-4" />
                        {scopeCeiling === 'own' ? 'Mine'
                            : scopeCeiling === 'department' ? 'My department'
                            : 'Mine + unassigned'}
                    </Button>
                    {scopeCeiling === 'lane' && (
                        <Button
                            size="sm"
                            variant={scope === 'all' ? 'default' : 'ghost'}
                            onClick={() => setScope('all')}
                        >
                            All
                        </Button>
                    )}
                </div>
            </div>




            <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
                <div className="space-y-6 lg:col-span-2">
                    <Section title="Waiting — for consultation">
                        <DataTable
                            columns={waitingColumns}
                            data={waiting}
                            searchPlaceholder="Search token, visit or patient…"
                        />
                    </Section>

                    <Section title={`${isToday ? 'Seen today' : 'Seen in period'} (${seenToday.length})`}>
                        <DataTable
                            columns={seenColumns}
                            data={seenToday}
                            searchPlaceholder="Search patient…"
                            pageSize={5}
                        />
                    </Section>
                </div>

                <div className="space-y-6">
                    <Section title={`In consultation (${inService.length})`}>
                        {inService.length === 0 && (
                            <p className="text-sm text-muted-foreground">Nobody with a doctor.</p>
                        )}
                        <div className="space-y-3">
                            {inService.map((t) => (
                                <ConsultCard key={t.id} token={t} tone="border-teal-200 bg-teal-50/50">
                                    {can('B5.2.view') && t.visit_id && (
                                        <Button size="sm" asChild>
                                            <Link href={url(`visits/${t.visit_id}/consult`)}>
                                                <FileText className="h-4 w-4" /> Open chart
                                            </Link>
                                        </Button>
                                    )}
                                </ConsultCard>
                            ))}
                        </div>
                    </Section>

                    <Section title={`Called — on the way (${called.length})`}>
                        {called.length === 0 && (
                            <p className="text-sm text-muted-foreground">No announcements out.</p>
                        )}
                        <div className="space-y-3">
                            {called.map((t) => (
                                <ConsultCard key={t.id} token={t} tone="border-amber-200 bg-amber-50/50">
                                    {can('B5.1.edit') && (
                                        <Button size="sm" onClick={() => start(t)}>
                                            <Play className="h-4 w-4" /> Start
                                        </Button>
                                    )}
                                </ConsultCard>
                            ))}
                        </div>
                    </Section>

                    <Section title={`No answer (${noAnswer.length})`}>
                        {noAnswer.length === 0 && (
                            <p className="text-sm text-muted-foreground">Every call answered.</p>
                        )}
                        <div className="space-y-3">
                            {noAnswer.map((t) => (
                                <ConsultCard key={t.id} token={t} tone="border-red-200 bg-red-50/40">
                                    {can('B5.1.edit') && (
                                        <Button size="sm" variant="outline" onClick={() => start(t)}>
                                            <Play className="h-4 w-4" /> Retry — start anyway
                                        </Button>
                                    )}
                                </ConsultCard>
                            ))}
                        </div>
                    </Section>
                </div>
            </div>
        </AppLayout>
    );
}
