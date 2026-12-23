import { useState } from 'react';
import { router } from '@inertiajs/react';
import {
    BellRing,
    CheckCheck,
    Clock,
    Lock,
    TriangleAlert,
} from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs/dialog';
import { FormField } from '@/src/components/ui/forms';
import { DateRangePicker } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDate } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const PRIORITY_VARIANT = { stat: 'destructive', urgent: 'warning', routine: 'outline' };
const FLAG_LABEL = { critical_low: 'CRIT LOW', critical_high: 'CRIT HIGH', panic: 'PANIC' };


/** B6.8 — the critical-value queue. Every C-4 alert sits here,
 *  oldest first, until a human acknowledges it with a note — the
 *  note is the proof the ward was told. Restricted alerts keep their
 *  severity but hide the analyte and the value without B6.R (S-9). */
export default function Alerts({ open, acknowledged, stats, filters }) {
        const { can } = usePermissions();



    const [ackTarget, setAckTarget] = useState(null);
    const [note, setNote] = useState('');

    // The range scopes the acknowledged lane only — open alerts are
    // live state, not a dated list.
    const apply = (over = {}) => router.get(url('laboratory/alerts'), {
        from: 'from' in over ? (over.from || undefined) : (filters?.from || undefined),
        to: 'to' in over ? (over.to || undefined) : (filters?.to || undefined),
    }, { preserveState: true, preserveScroll: true });

    const ranged = Boolean(filters?.from || filters?.to);
    const rangeLabel = filters?.from === filters?.to
        ? formatDate(filters?.from)
        : `${formatDate(filters?.from)} → ${formatDate(filters?.to)}`;

    const submitAck = () => router.post(
        url(`laboratory/alerts/${ackTarget.id}/acknowledge`), { note }, {
            preserveScroll: true,
            onSuccess: () => { setAckTarget(null); setNote(''); },
        });

    const patientCell = ({ row }) => {
        const p = row.original.patient;
        return p ? (
            <div className="flex flex-col">
                <span className="font-medium">{p.name}</span>
                <span className="text-xs text-muted-foreground">
                    {p.mrn}{p.sex ? ` · ${p.sex}` : ''}{p.age ? ` · ${p.age}` : ''}
                </span>
            </div>
        ) : '—';
    };

    const openColumns = [
        {
            accessorKey: 'waiting_min',
            header: 'Waiting',
            cell: ({ row }) => {
                const m = row.original.waiting_min;
                const hot = m !== null && m >= 30;
                return (
                    <span className={cn('flex items-center gap-1 text-sm font-medium',
                        hot ? 'text-red-700' : 'text-muted-foreground')}>
                        <Clock className="h-3.5 w-3.5" />
                        {m === null ? '—' : m >= 60 ? `${Math.floor(m / 60)}h ${m % 60}m` : `${m}m`}
                    </span>
                );
            },
        },
        {
            accessorKey: 'parameter',
            header: 'Value',
            cell: ({ row }) => {
                const a = row.original;
                return (
                    <div className="flex flex-col">
                        <span className="flex items-center gap-1.5 font-medium">
                            {a.parameter}
                            {a.restricted && <Lock className="h-3 w-3 text-muted-foreground" />}
                            <Badge variant="destructive" className="text-[10px]">
                                <TriangleAlert className="mr-0.5 h-3 w-3" />
                                {FLAG_LABEL[a.flag] ?? a.flag}
                            </Badge>
                            {a.occurrences > 1 && (
                                <Badge variant="outline" className="text-[10px]"
                                    title="This analyte re-fired on a newer result version while the alert was still open">
                                    ×{a.occurrences}
                                </Badge>
                            )}
                        </span>
                        <span className="text-xs text-muted-foreground">
                            {a.value !== null ? `${a.value}${a.unit ? ` ${a.unit}` : ''}` : 'value masked — B6.R'}
                            {a.test ? ` · ${a.test}` : ''}
                        </span>
                    </div>
                );
            },
        },
        { accessorKey: 'patient', header: 'Patient', cell: patientCell },
        {
            accessorKey: 'accession',
            header: 'Accession',
            cell: ({ row }) => (
                <div className="flex flex-col">
                    <span className="font-mono text-xs">{row.original.accession ?? '—'}</span>
                    <span className="text-xs text-muted-foreground">{row.original.visit_number}</span>
                </div>
            ),
        },
        {
            accessorKey: 'priority',
            header: 'Priority',
            cell: ({ getValue }) => getValue() ? (
                <Badge variant={PRIORITY_VARIANT[getValue()] ?? 'outline'}>{getValue().toUpperCase()}</Badge>
            ) : '—',
        },
        {
            accessorKey: 'raised_at',
            header: 'Raised',
            cell: ({ getValue }) => <span className="text-xs text-muted-foreground">{getValue()}</span>,
        },
        {
            id: 'actions',
            header: '',
            cell: ({ row }) => can('B6.8.approve') && (
                <div className="flex justify-end">
                    <Button size="sm" onClick={() => { setAckTarget(row.original); setNote(''); }}>
                        <CheckCheck className="h-4 w-4" /> Acknowledge
                    </Button>
                </div>
            ),
        },
    ];

    const ackColumns = [
        {
            accessorKey: 'parameter',
            header: 'Value',
            cell: ({ row }) => {
                const a = row.original;
                return (
                    <div className="flex flex-col">
                        <span className="flex items-center gap-1.5 font-medium">
                            {a.parameter}
                            {a.restricted && <Lock className="h-3 w-3 text-muted-foreground" />}
                        </span>
                        <span className="text-xs text-muted-foreground">
                            {a.value !== null ? `${a.value}${a.unit ? ` ${a.unit}` : ''}` : 'value masked'}
                            {a.test ? ` · ${a.test}` : ''}
                        </span>
                    </div>
                );
            },
        },
        { accessorKey: 'patient', header: 'Patient', cell: patientCell },
        {
            accessorKey: 'ack_note',
            header: 'Acknowledgement',
            cell: ({ getValue }) => <span className="text-sm">{getValue()}</span>,
        },
        {
            accessorKey: 'acknowledged_by',
            header: 'Closed',
            cell: ({ row }) => (
                <span className="text-xs text-muted-foreground">
                    {row.original.acknowledged_by} · {row.original.acknowledged_at}
                </span>
            ),
        },
    ];

    return (
        <AppLayout
            title="Critical value alerts"
            description={`${stats.open} open — a critical value cannot be silently dismissed.`}
            breadcrumbs={[{ label: 'Laboratory' }, { label: 'Critical Alerts' }]}
        >



            <div className="mb-4 grid grid-cols-2 gap-4 md:grid-cols-4">
                <StatCard title="Open alerts" value={stats.open} icon={BellRing} />
                <StatCard title="Oldest waiting (min)" value={stats.oldest_min} icon={Clock} />
                <StatCard title="Acknowledged today" value={stats.ack_today} icon={CheckCheck} />
            </div>

            <Section title={`Open — awaiting acknowledgement (${open.length})`}>
                {open.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        Nothing open — critical flags from result entry raise here automatically.
                    </p>
                ) : (
                    <DataTable columns={openColumns} data={open} pageSize={15}
                        searchPlaceholder="Search patient, test or analyte…" />
                )}
            </Section>

            <Section title={ranged ? `Recently acknowledged — ${rangeLabel}` : 'Recently acknowledged'} className="mt-6"
                actions={(
                    <DateRangePicker className="w-72"
                        value={{ from: filters?.from ?? '', to: filters?.to ?? '' }}
                        onChange={(r) => apply({ from: r.from, to: r.to })} />
                )}>
                {acknowledged.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {ranged ? 'No acknowledgements in this window.' : 'No acknowledgements yet.'}
                    </p>
                ) : (
                    <DataTable columns={ackColumns} data={acknowledged} pageSize={10}
                        searchPlaceholder="Search…" />
                )}
            </Section>

            <Dialog open={!!ackTarget} onOpenChange={(v) => !v && setAckTarget(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Acknowledge critical value</DialogTitle>
                        <DialogDescription>
                            {ackTarget?.patient?.name} · {ackTarget?.parameter}
                            {ackTarget?.value !== null && ackTarget?.value !== undefined
                                ? ` — ${ackTarget.value}${ackTarget.unit ? ` ${ackTarget.unit}` : ''}` : ''}.
                            {' '}Record what was done — the note is the proof of notification.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Acknowledgement note" required
                        hint="e.g. Dr X informed at 14:30 — repeat sample sent">
                        <textarea
                            value={note}
                            onChange={(e) => setNote(e.target.value)}
                            maxLength={300}
                            rows={3}
                            className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm"
                        />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setAckTarget(null)}>Cancel</Button>
                        <Button disabled={note.trim().length === 0} onClick={submitAck}>
                            <CheckCheck className="h-4 w-4" /> Acknowledge
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
