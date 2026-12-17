import { Link, router, usePage } from '@inertiajs/react';
import {
    BellRing,
    CheckCircle2,
    Hourglass,
    Megaphone,
    PhoneOff,
    Play,
    RotateCcw,
    Ticket,
} from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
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
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDate } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const TYPE_VARIANTS = { appointment: 'secondary', walk_in: 'info', emergency: 'destructive' };

function Section({ title, children, className }) {
    return (
        <section className={cn('rounded-lg border bg-white p-6 shadow-sm', className)}>
            <h2 className="mb-4 text-sm font-semibold">{title}</h2>
            {children}
        </section>
    );
}

/** A live queue card — big token label, patient, and the actions the
 *  token's status allows (called → start/no-answer, in_service →
 *  done, no_answer → recall). */
function TokenCard({ token, tone, children }) {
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
                {token.visit_number}
                {token.called_at ? ` · called ${token.called_at}` : ''}
                {token.recall_count > 0 ? ` · ×${token.recall_count} recalls` : ''}
            </div>
            {children && <div className="mt-3 flex flex-wrap gap-2">{children}</div>}
        </div>
    );
}

/** B3.2 — the queue desk: announce waiting tokens, begin service,
 *  park no-answers, recall them, and end service (which walks the
 *  visit to its next state — triage done joins the doctor's queue). */
export default function QueueDesk({ servicePoint, servicePoints, waiting, called, inService, noAnswer, stats }) {
    const { flash, errors } = usePage().props;
    const { can } = usePermissions();

    const act = (token, action) =>
        router.post(url(`visits/queue/tokens/${token.id}/${action}`), {}, { preserveScroll: true });

    const callNext = () =>
        router.post(url('visits/queue/call-next'), { service_point: servicePoint }, { preserveScroll: true });

    const errorText = Object.values(errors ?? {}).flat().join(' ');

    const waitingColumns = [
        {
            accessorKey: 'label',
            header: 'Token',
            cell: ({ getValue }) => <Badge variant="info" className="font-mono text-sm">{getValue()}</Badge>,
        },
        { accessorKey: 'visit_number', header: 'Visit' },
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
                        <span className="text-xs text-muted-foreground">{p.mrn}</span>
                    </div>
                );
            },
        },
        {
            accessorKey: 'visit_type',
            header: 'Type',
            cell: ({ getValue }) => (
                <Badge variant={TYPE_VARIANTS[getValue()] ?? 'outline'}>
                    {String(getValue() ?? '').replace('_', ' ')}
                </Badge>
            ),
        },
        {
            accessorKey: 'priority',
            header: 'Priority',
            cell: ({ getValue }) => getValue() ? <PriorityBadge priority={getValue()} /> : '—',
        },
        { accessorKey: 'doctor', header: 'Doctor', cell: ({ getValue }) => getValue() ?? '—' },
        {
            accessorKey: 'waited_min',
            header: 'Waiting',
            cell: ({ getValue }) => `${getValue()} min`,
        },
        {
            id: 'actions',
            header: '',
            cell: ({ row }) => {
                const t = row.original;
                if (!can('B3.2.edit')) return null;
                return (
                    <Tooltip delayDuration={0}>
                        <TooltipTrigger asChild>
                            <Button size="sm" onClick={() => act(t, 'call')}>
                                <Megaphone className="h-4 w-4" /> Call
                            </Button>
                        </TooltipTrigger>
                        <TooltipContent>Announce {t.label}</TooltipContent>
                    </Tooltip>
                );
            },
        },
    ];

    return (
        <AppLayout
            title="Queue desk"
            description={`${formatDate(new Date())} — ${servicePoints.find((p) => p.key === servicePoint)?.label ?? servicePoint} queue · ${stats.waiting} waiting.`}
            breadcrumbs={[{ label: 'Visits' }, { label: 'Queue desk' }]}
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

            {/* Service-point tabs — the desk is generic over points. */}
            <div className="mb-4 flex flex-wrap items-center gap-2">
                {servicePoints.map((p) => (
                    <Link
                        key={p.key}
                        href={url(`visits/queue?point=${p.key}`)}
                        className={cn(
                            'rounded-md border px-3 py-1.5 text-sm font-medium transition-colors',
                            p.key === servicePoint
                                ? 'border-teal-600 bg-teal-600 text-white'
                                : 'bg-white text-muted-foreground hover:bg-muted',
                        )}
                    >
                        {p.label}
                    </Link>
                ))}
                {can('B3.2.edit') && (
                    <Button className="ml-auto" onClick={callNext} disabled={stats.waiting === 0}>
                        <Megaphone className="h-4 w-4" /> Call next
                    </Button>
                )}
            </div>

            <div className="mb-6 grid grid-cols-2 gap-4 md:grid-cols-5">
                <StatCard title="Waiting" value={stats.waiting} icon={Hourglass} />
                <StatCard title="Called" value={stats.called} icon={BellRing} />
                <StatCard title="In service" value={stats.in_service} icon={Ticket} />
                <StatCard title="No answer" value={stats.no_answer} icon={PhoneOff} />
                <StatCard title="Served today" value={stats.done} icon={CheckCircle2} />
            </div>

            <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
                <Section
                    title={`Waiting — ${servicePoints.find((p) => p.key === servicePoint)?.label ?? ''}`}
                    className="lg:col-span-2"
                >
                    <DataTable
                        columns={waitingColumns}
                        data={waiting}
                        searchPlaceholder="Search token, visit or patient…"
                    />
                </Section>

                <div className="space-y-6">
                    <Section title={`In service (${inService.length})`}>
                        {inService.length === 0 && (
                            <p className="text-sm text-muted-foreground">Nobody at the desk.</p>
                        )}
                        <div className="space-y-3">
                            {inService.map((t) => (
                                <TokenCard key={t.id} token={t} tone="border-teal-200 bg-teal-50/50">
                                    {can('B3.2.edit') && (
                                        <Button size="sm" onClick={() => act(t, 'done')}>
                                            <CheckCircle2 className="h-4 w-4" /> Done
                                        </Button>
                                    )}
                                </TokenCard>
                            ))}
                        </div>
                    </Section>

                    <Section title={`Called — on the way (${called.length})`}>
                        {called.length === 0 && (
                            <p className="text-sm text-muted-foreground">No announcements out.</p>
                        )}
                        <div className="space-y-3">
                            {called.map((t) => (
                                <TokenCard key={t.id} token={t} tone="border-amber-200 bg-amber-50/50">
                                    {can('B3.2.edit') && (
                                        <>
                                            <Button size="sm" onClick={() => act(t, 'start')}>
                                                <Play className="h-4 w-4" /> Start
                                            </Button>
                                            <Button size="sm" variant="outline" onClick={() => act(t, 'no-answer')}>
                                                <PhoneOff className="h-4 w-4" /> No answer
                                            </Button>
                                        </>
                                    )}
                                </TokenCard>
                            ))}
                        </div>
                    </Section>

                    <Section title={`No answer (${noAnswer.length})`}>
                        {noAnswer.length === 0 && (
                            <p className="text-sm text-muted-foreground">Every call answered.</p>
                        )}
                        <div className="space-y-3">
                            {noAnswer.map((t) => (
                                <TokenCard key={t.id} token={t} tone="border-red-200 bg-red-50/40">
                                    {can('B3.2.edit') && (
                                        <Button size="sm" variant="outline" onClick={() => act(t, 'recall')}>
                                            <RotateCcw className="h-4 w-4" /> Recall
                                        </Button>
                                    )}
                                </TokenCard>
                            ))}
                        </div>
                    </Section>
                </div>
            </div>
        </AppLayout>
    );
}
