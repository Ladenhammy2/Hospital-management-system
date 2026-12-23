import { useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import {
    Ban,
    CircleSlash,
    FlaskConical,
    Lock,
    PackageCheck,
    Printer,
    ScanLine,
    TestTube,
} from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs';
import { FormField } from '@/src/components/ui/forms';
import { DateRangePicker } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatCurrency, formatDate } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const PRIORITY_VARIANT = { stat: 'destructive', urgent: 'warning', routine: 'outline' };
const STATUS_VARIANT = { collected: 'warning', received: 'success', rejected: 'destructive' };


/** B6.1 — the lab worklist: orders waiting for a draw, the tubes in
 *  flight, today's rejects. Collect → accession + label → receive
 *  (scan or button) → reject with a reason. */
export default function Worklist({
    orders, bench, rejectedToday, stats, section, filters,
    sectionOptions, methodOptions, containerOptions, rejectionReasonOptions,
}) {
        const { can } = usePermissions();

    const [collectTarget, setCollectTarget] = useState(null); // {order, group}
    const [methodId, setMethodId] = useState('');
    const [containerId, setContainerId] = useState('');
    const [rejectTarget, setRejectTarget] = useState(null);
    const [reasonId, setReasonId] = useState('');
    const [rejectNote, setRejectNote] = useState('');
    const [accession, setAccession] = useState('');




    const openCollect = (order, group) => {
        setCollectTarget({ order, group });
        setMethodId('');
        setContainerId(group.container_id ? String(group.container_id) : '');
    };

    const submitCollect = () => {
        router.post(
            url(`laboratory/orders/${collectTarget.order.id}/collect`),
            {
                item_ids: collectTarget.group.items.map((i) => i.id),
                collection_method_id: methodId || null,
                container_id: containerId || null,
            },
            { preserveScroll: true, onSuccess: () => setCollectTarget(null) }
        );
    };

    const submitReject = () => {
        router.post(
            url(`laboratory/samples/${rejectTarget.id}/reject`),
            { rejection_reason_id: reasonId || null, note: rejectNote || null },
            { preserveScroll: true, onSuccess: () => { setRejectTarget(null); setReasonId(''); setRejectNote(''); } }
        );
    };

    const scanReceive = (e) => {
        e.preventDefault();
        const acc = accession.trim();
        if (!acc) return;
        router.post(url('laboratory/samples/receive'), { accession_number: acc }, {
            preserveScroll: true,
            onSuccess: () => setAccession(''),
        });
    };

    // Section filter + rejects window travel together: 'from' in
    // over = an explicit picker change (clearing → back to today).
    // The orders backlog and the bench are live lanes — only the
    // rejects lane dates.
    const apply = (over = {}) => router.get(url('laboratory'), {
        section: 'section' in over ? (over.section || undefined) : (section || undefined),
        from: 'from' in over ? (over.from || undefined) : (filters?.from || undefined),
        to: 'to' in over ? (over.to || undefined) : (filters?.to || undefined),
    }, { preserveState: true, preserveScroll: true });

    const setSection = (v) => apply({ section: v });

    const isToday = (filters?.from ?? '') !== '' && filters.from === filters.to
        && filters.from === new Date().toISOString().slice(0, 10);
    const rangeLabel = filters?.from === filters?.to
        ? formatDate(filters?.from)
        : `${formatDate(filters?.from)} → ${formatDate(filters?.to)}`;

    const benchColumns = useMemo(() => [
        {
            accessorKey: 'accession_number',
            header: 'Accession',
            cell: ({ getValue }) => <span className="font-mono text-sm font-semibold">{getValue()}</span>,
        },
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
            accessorKey: 'specimen',
            header: 'Tube',
            cell: ({ row }) => (
                <div className="flex flex-col text-xs">
                    <span>{row.original.specimen ?? '—'}</span>
                    <span className="text-muted-foreground">
                        {row.original.container}{row.original.container_colour ? ` · ${row.original.container_colour}` : ''}
                    </span>
                </div>
            ),
        },
        {
            accessorKey: 'tests',
            header: 'Tests',
            cell: ({ getValue }) => <span className="text-xs">{getValue().join(', ')}</span>,
        },
        {
            accessorKey: 'status',
            header: 'Status',
            cell: ({ getValue, row }) => (
                <div className="flex flex-col gap-0.5">
                    <Badge variant={STATUS_VARIANT[getValue()] ?? 'outline'} className="w-fit">{getValue()}</Badge>
                    <span className="text-[10px] text-muted-foreground">
                        {row.original.collected_by ? `${row.original.collected_by} · ${row.original.collected_at}` : ''}
                        {row.original.received_by ? ` → ${row.original.received_by} · ${row.original.received_at}` : ''}
                    </span>
                </div>
            ),
        },
        {
            id: 'actions',
            header: '',
            cell: ({ row }) => {
                const s = row.original;
                return (
                    <div className="flex flex-wrap gap-1.5">
                        {can('B6.2.view') && (
                            <Button size="sm" variant="outline" asChild>
                                <Link href={url(`laboratory/samples/${s.id}/label`)}>
                                    <Printer className="h-3.5 w-3.5" /> Label
                                </Link>
                            </Button>
                        )}
                        {can('B6.3.edit') && s.status === 'collected' && (
                            <Button size="sm" onClick={() => router.post(
                                url(`laboratory/samples/${s.id}/receive`), {}, { preserveScroll: true })}>
                                <PackageCheck className="h-4 w-4" /> Receive
                            </Button>
                        )}
                        {can('B6.4.edit') && s.status !== 'rejected' && (
                            <Button size="sm" variant="outline" onClick={() => setRejectTarget(s)}>
                                <Ban className="h-4 w-4" /> Reject
                            </Button>
                        )}
                    </div>
                );
            },
        },
    ], [can]);

    const rejectColumns = useMemo(() => [
        {
            accessorKey: 'accession_number', header: 'Accession',
            cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}</span>,
        },
        { accessorKey: 'patient', header: 'Patient', cell: ({ row }) => row.original.patient?.name ?? '—' },
        {
            accessorKey: 'rejection_reason', header: 'Reason',
            cell: ({ row }) => (
                <div className="flex flex-col text-xs">
                    <span className="font-medium text-red-700">{row.original.rejection_reason}</span>
                    {row.original.rejection_note && <span className="text-muted-foreground">{row.original.rejection_note}</span>}
                </div>
            ),
        },
        { accessorKey: 'rejected_by', header: 'By', cell: ({ row }) => (
            <span className="text-xs text-muted-foreground">{row.original.rejected_by} · {row.original.rejected_at}</span>
        ) },
    ], []);

    return (
        <AppLayout
            title="Laboratory worklist"
            description={`${formatDate(new Date())} — ${stats.to_collect} test(s) awaiting collection · ${stats.received} received at the bench.`}
            breadcrumbs={[{ label: 'Laboratory' }, { label: 'Worklist' }]}
        >



            <div className="mb-4 flex flex-wrap items-center justify-between gap-4">
                <div className="grid flex-1 grid-cols-2 gap-4 md:grid-cols-4">
                    <StatCard title="Awaiting collection" value={stats.to_collect} icon={TestTube} />
                    <StatCard title="Drawn — in transit" value={stats.drawn} icon={FlaskConical} />
                    <StatCard title="Received" value={stats.received} icon={PackageCheck} />
                    <StatCard title={isToday ? 'Rejected today' : 'Rejected'} value={stats.rejected} icon={CircleSlash} />
                </div>
                <SearchableSelect
                    value={section ?? ''}
                    onChange={(v) => setSection(v)}
                    placeholder="All sections"
                    options={sectionOptions}
                    className="w-44 bg-white"
                />
            </div>

            <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
                <div className="space-y-6 lg:col-span-2">
                    <Section title={`Orders awaiting collection (${orders.length})`}>
                        {orders.length === 0 && (
                            <p className="text-sm text-muted-foreground">
                                Nothing waiting for a draw — the bench is caught up.
                            </p>
                        )}
                        <div className="space-y-3">
                            {orders.map((o) => (
                                <div key={o.id} className={cn('rounded-lg border p-4',
                                    o.priority === 'stat' ? 'border-red-300 bg-red-50/50'
                                        : o.priority === 'urgent' ? 'border-amber-300 bg-amber-50/40' : '')}>
                                    <div className="flex items-start justify-between gap-2">
                                        <div>
                                            <div className="flex items-center gap-2">
                                                <span className="font-medium">{o.patient?.name ?? '—'}</span>
                                                <Badge variant={PRIORITY_VARIANT[o.priority] ?? 'outline'} className="text-[10px]">
                                                    {o.priority.toUpperCase()}
                                                </Badge>
                                                {o.payment_gate && (
                                                    <Badge variant="warning" className="text-[10px]">
                                                        AWAITING PAYMENT — {o.payment_gate.invoice}
                                                    </Badge>
                                                )}
                                            </div>
                                            <div className="mt-0.5 text-xs text-muted-foreground">
                                                {o.patient?.mrn}{o.patient?.sex ? ` · ${o.patient.sex}` : ''}
                                                {o.patient?.age ? ` · ${o.patient.age}` : ''}
                                                {' · '}{o.visit_number} · {o.doctor} · {o.ordered_at}
                                                <span className={cn('ml-1', o.waited_min > 60 && 'font-medium text-amber-700')}>
                                                    ({o.waited_min} min ago)
                                                </span>
                                            </div>
                                            {o.clinical_note && (
                                                <div className="mt-1 text-xs italic text-muted-foreground">“{o.clinical_note}”</div>
                                            )}
                                        </div>
                                    </div>
                                    <div className="mt-3 space-y-2">
                                        {o.specimen_groups.map((g, gi) => (
                                            <div key={gi} className="flex flex-wrap items-center justify-between gap-2 rounded border bg-white/70 px-3 py-2">
                                                <div>
                                                    <div className="text-xs font-semibold uppercase tracking-wide text-teal-800">
                                                        <TestTube className="mr-1 inline h-3.5 w-3.5" />{g.specimen}
                                                        {g.container && <span className="ml-1 font-normal text-muted-foreground">→ {g.container}</span>}
                                                    </div>
                                                    <div className="mt-0.5 flex flex-wrap gap-x-3 gap-y-0.5 text-xs text-muted-foreground">
                                                        {g.items.map((i) => (
                                                            <span key={i.id}>
                                                                {i.restricted && <Lock className="mr-0.5 inline h-3 w-3" />}
                                                                {i.test}
                                                                {i.fasting && <Badge variant="warning" className="ml-1 px-1 text-[9px]">FASTING</Badge>}
                                                                {i.overdue && <Badge variant="destructive" className="ml-1 px-1 text-[9px]">OVERDUE</Badge>}
                                                            </span>
                                                        ))}
                                                    </div>
                                                </div>
                                                {can('B6.2.edit') && (
                                                    o.payment_gate ? (
                                                        <Badge variant="outline" className="text-[10px]">
                                                            Pay first — {formatCurrency(o.payment_gate.total)}
                                                        </Badge>
                                                    ) : (
                                                        <Button size="sm" onClick={() => openCollect(o, g)}>
                                                            Collect {g.items.length > 1 ? `(${g.items.length})` : ''}
                                                        </Button>
                                                    )
                                                )}
                                            </div>
                                        ))}
                                    </div>
                                </div>
                            ))}
                        </div>
                    </Section>

                    <Section title={`Rejected ${isToday ? 'today' : `— ${rangeLabel}`} (${rejectedToday.length})`}
                        actions={(
                            <DateRangePicker className="w-72"
                                value={{ from: filters?.from ?? '', to: filters?.to ?? '' }}
                                onChange={(r) => apply({ from: r.from, to: r.to })} />
                        )}>
                        {rejectedToday.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                {isToday ? 'No rejects today.' : 'No rejects in this window.'}
                            </p>
                        ) : (
                            <DataTable columns={rejectColumns} data={rejectedToday} pageSize={5}
                                searchPlaceholder="Search accession…" />
                        )}
                    </Section>
                </div>

                <div className="space-y-6">
                    <Section title={`Samples on the bench (${bench.length})`}>
                        {can('B6.3.edit') && (
                            <form onSubmit={scanReceive} className="mb-4 flex gap-2">
                                <div className="relative flex-1">
                                    <ScanLine className="absolute left-2.5 top-2.5 h-4 w-4 text-muted-foreground" />
                                    <input
                                        value={accession}
                                        onChange={(e) => setAccession(e.target.value)}
                                        placeholder="Scan / type accession (LAB-…)"
                                        className="h-9 w-full rounded-md border border-input bg-white pl-8 pr-3 font-mono text-sm shadow-sm"
                                    />
                                </div>
                                <Button type="submit" size="sm" disabled={!accession.trim()}>Receive</Button>
                            </form>
                        )}
                        {bench.length === 0 ? (
                            <p className="text-sm text-muted-foreground">No tubes in flight.</p>
                        ) : (
                            <DataTable columns={benchColumns} data={bench} pageSize={8}
                                searchPlaceholder="Search accession…" />
                        )}
                    </Section>
                </div>
            </div>

            {/* B6.2 — collect dialog */}
            <Dialog open={!!collectTarget} onOpenChange={(v) => !v && setCollectTarget(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Collect — {collectTarget?.group.specimen}</DialogTitle>
                        <DialogDescription>
                            {collectTarget?.order.patient?.name} · {collectTarget?.order.patient?.mrn}
                            {' '}· the accession number mints on confirm and prints on the tube label.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-4">
                        <div className="rounded border bg-muted/30 px-3 py-2 text-sm">
                            {collectTarget?.group.items.map((i) => i.test).join(' · ')}
                        </div>
                        <FormField label="Collection method" hint="How the specimen is drawn">
                            <SearchableSelect
                                value={methodId}
                                onChange={(v) => setMethodId(v)}
                                placeholder="— choose —"
                                options={methodOptions}
                            />
                        </FormField>
                        <FormField label="Container" hint="The tube the draw lands in">
                            <SearchableSelect
                                value={containerId}
                                onChange={(v) => setContainerId(v)}
                                placeholder="— choose —"
                                options={containerOptions.map((c) => ({
                                    value: c.id,
                                    label: `${c.name}${c.colour ? ` (${c.colour})` : ''}`,
                                }))}
                            />
                        </FormField>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setCollectTarget(null)}>Cancel</Button>
                        <Button onClick={submitCollect}>
                            <TestTube className="h-4 w-4" /> Confirm collection
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* B6.4 — reject dialog */}
            <Dialog open={!!rejectTarget} onOpenChange={(v) => !v && setRejectTarget(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Reject {rejectTarget?.accession_number}</DialogTitle>
                        <DialogDescription>
                            The tube is refused; its tests go back on the draw list for recollection.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-4">
                        <FormField label="Rejection reason" required hint="A6.16 — why this specimen is unusable">
                            <SearchableSelect
                                value={reasonId}
                                onChange={(v) => setReasonId(v)}
                                placeholder="— choose —"
                                options={rejectionReasonOptions}
                            />
                        </FormField>
                        <FormField label="Note" hint="Optional detail for the ordering clinician">
                            <input
                                value={rejectNote}
                                onChange={(e) => setRejectNote(e.target.value)}
                                maxLength={300}
                                className="h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm"
                            />
                        </FormField>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setRejectTarget(null)}>Cancel</Button>
                        <Button variant="destructive" disabled={!reasonId} onClick={submitReject}>
                            <Ban className="h-4 w-4" /> Reject sample
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
