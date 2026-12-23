import { useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import {
    CalendarClock,
    CircleCheck,
    ClipboardCheck,
    DoorOpen,
    FileSignature,
    PackagePlus,
    Play,
    Printer,
    Scissors,
    Trash2,
    TriangleAlert,
    Upload,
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
import { formatCurrency } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';


const PRIORITY_VARIANT = { stat: 'destructive', urgent: 'warning', routine: 'outline' };


/** B4.6 — the procedure room's worklist: order lines flowing ordered →
 *  scheduled → in_progress → done. Consultation-originated `ordered`
 *  lines can start directly (an unbooked start stamps an implicit slot —
 *  same as the imaging desk's unbooked perform); the booked lane keeps
 *  rebook/drop verbs for genuine slot management. A patient-papered
 *  unpaid bill gates booking and starting (B5.9↔B9). */
export default function Worklist({ lanes, stats, filters, roomOptions = [], consumableOptions = [] }) {
        const { can } = usePermissions();

    const [scheduleTarget, setScheduleTarget] = useState(null);
    const [slot, setSlot] = useState('');
    const [roomId, setRoomId] = useState('');
    const [unscheduleTarget, setUnscheduleTarget] = useState(null);
    const [dropReason, setDropReason] = useState('');
    const [startTarget, setStartTarget] = useState(null);
    const [consent, setConsent] = useState({ obtained: false, note: '' });
    const [completeTarget, setCompleteTarget] = useState(null);
    const [performNote, setPerformNote] = useState('');
    // B4.10 — the materials block: kit lines prefill, ad-hoc rows add,
    // FEFO picks by default with a per-line manual batch override.
    const [materials, setMaterials] = useState([]);
    const [batchFeeds, setBatchFeeds] = useState({});
    // B4.11 — consent-scan uploads inside the schedule/start dialogs.
    const [docFiles, setDocFiles] = useState([]);
    const [docUploading, setDocUploading] = useState(false);


    const applyFilter = (key, value) => router.get(
        url('procedure-room'),
        { ...filters, [key]: value || undefined },
        { preserveState: true, preserveScroll: true });

    const applyRange = ({ from, to }) => router.get(
        url('procedure-room'),
        { ...filters, from: from || undefined, to: to || undefined },
        { preserveState: true, preserveScroll: true });

    // Rooms this line can take: a theatre case books theatre (or a
    // procedure room in a pinch); others book procedure/treatment —
    // the same sets the service enforces.
    const roomsFor = (item) => roomOptions.filter((r) =>
        (item?.theatre ? ['theatre', 'procedure'] : ['procedure', 'treatment'])
            .includes(r.room_type));

    const consentPayload = (i) => ({
        consent_obtained: consent.obtained || !!i?.consent_obtained,
        consent_note: consent.note || null,
    });

    const openSchedule = (item) => {
        setScheduleTarget(item);
        setSlot(item.scheduled_for ?? '');
        setRoomId(item.room_id ?? '');
        setConsent({ obtained: !!item.consent_obtained, note: item.consent_note ?? '' });
    };
    const submitSchedule = () => router.post(
        url(`procedure-room/items/${scheduleTarget.id}/schedule`),
        { scheduled_for: slot, room_id: roomId || undefined, ...consentPayload(scheduleTarget) },
        { preserveScroll: true, onSuccess: () => setScheduleTarget(null) });

    const openStart = (item) => {
        setStartTarget(item);
        setConsent({ obtained: !!item.consent_obtained, note: item.consent_note ?? '' });
    };
    const submitStart = () => router.post(
        url(`procedure-room/items/${startTarget.id}/start`),
        consentPayload(startTarget),
        { preserveScroll: true, onSuccess: () => setStartTarget(null) });

    const submitUnschedule = () => router.post(
        url(`procedure-room/items/${unscheduleTarget.id}/unschedule`),
        { reason: dropReason || null },
        { preserveScroll: true, onSuccess: () => { setUnscheduleTarget(null); setDropReason(''); } });

    const openComplete = (item) => {
        setCompleteTarget(item);
        setPerformNote('');
        setBatchFeeds({});
        setMaterials((item.kit ?? []).map((k) => ({
            drug_id: k.drug_id, label: k.drug,
            qty_used: String(k.default_qty), unit: k.unit,
            required: k.required, manual: false, batch_id: '', pick_reason: '',
        })));
    };
    const setMat = (i, patch) => setMaterials((ms) => ms.map((m, j) => (j === i ? { ...m, ...patch } : m)));
    const addMat = () => setMaterials((ms) => [...ms, {
        drug_id: '', label: '', qty_used: '1', unit: '',
        required: false, manual: false, batch_id: '', pick_reason: '',
    }]);
    const removeMat = (i) => setMaterials((ms) => ms.filter((_, j) => j !== i));
    const loadBatches = (item, drugId) => {
        if (!drugId || batchFeeds[drugId]) return;
        fetch(url(`procedure-room/items/${item.id}/consumables/${drugId}/batches`))
            .then((r) => r.json())
            .then((d) => setBatchFeeds((f) => ({ ...f, [drugId]: d })));
    };
    const uploadDocs = (itemId) => {
        if (docFiles.length === 0) return;
        setDocUploading(true);
        router.post(url(`procedure-room/items/${itemId}/consent-docs`), { documents: docFiles }, {
            forceFormData: true, preserveScroll: true,
            onFinish: () => { setDocUploading(false); setDocFiles([]); },
        });
    };
    const submitComplete = () => router.post(
        url(`procedure-room/items/${completeTarget.id}/complete`),
        {
            perform_note: performNote || null,
            materials: materials
                .filter((m) => m.drug_id && Number(m.qty_used) > 0)
                .map((m) => ({
                    drug_id: m.drug_id,
                    qty_used: Number(m.qty_used),
                    batch_id: m.manual && m.batch_id ? Number(m.batch_id) : undefined,
                    pick_reason: m.manual ? m.pick_reason || null : null,
                })),
        },
        { preserveScroll: true, onSuccess: () => { setCompleteTarget(null); setPerformNote(''); setMaterials([]); } });

    const patientCell = (p) => p ? (
        <div className="flex flex-col">
            <span className="font-medium">
                {p.name}
                {p.walkin && (
                    <Badge variant="secondary" className="ml-1.5 px-1 text-[9px]">WALK-IN</Badge>
                )}
            </span>
            <span className="text-xs text-muted-foreground">
                {p.mrn ?? 'unregistered'}{p.sex ? ` · ${p.sex}` : ''}{p.age ? ` · ${p.age}` : ''}
            </span>
        </div>
    ) : '—';

    const procedureCell = (i) => (
        <div className="flex flex-col">
            <span className="font-medium">
                {i.procedure}{i.site ? ` (${i.site})` : ''}
                {i.priority !== 'routine' && (
                    <Badge variant={PRIORITY_VARIANT[i.priority]} className="ml-1.5 px-1 text-[9px]">
                        {i.priority?.toUpperCase()}
                    </Badge>
                )}
            </span>
            <span className="text-xs text-muted-foreground">
                {[i.category, i.code, i.anesthesia && `${i.anesthesia} anaesthesia`,
                    i.duration_min && `${i.duration_min} min`, i.indication && `for ${i.indication}`]
                    .filter(Boolean).join(' · ')}
            </span>
            <span className="mt-0.5 inline-flex items-center gap-1">
                {i.theatre && (
                    <Badge variant="secondary" className="px-1 text-[9px]">theatre</Badge>
                )}
                {i.consent_required && !i.consent_obtained && (
                    <Badge variant="destructive" className="px-1 text-[9px]">consent required</Badge>
                )}
                {i.consent_required && i.consent_obtained && (
                    <Badge variant="success" className="px-1 text-[9px]">
                        consent ✓{i.consent_docs > 0 ? ` +${i.consent_docs}📎` : ''}
                    </Badge>
                )}
                {i.overdue && (
                    <Badge variant="destructive" className="px-1 text-[9px]">overdue — wanted {i.requested_for}</Badge>
                )}
                {!i.overdue && i.requested_for && (
                    <span className="text-[10px] text-muted-foreground">wanted {i.requested_for}</span>
                )}
            </span>
            {i.payment_gate && (
                <Badge variant="warning" className="mt-0.5 px-1 text-[9px]">
                    AWAITING PAYMENT — {i.payment_gate.invoice}
                </Badge>
            )}
        </div>
    );

    const baseColumns = (extra) => ([
        { accessorKey: 'patient', header: 'Patient', cell: ({ row }) => patientCell(row.original.patient) },
        { accessorKey: 'procedure', header: 'Procedure', cell: ({ row }) => procedureCell(row.original) },
        {
            accessorKey: 'ordered_at', header: 'Ordered',
            cell: ({ row }) => (
                <div className="flex flex-col text-xs">
                    <span>{row.original.ordered_by}</span>
                    <span className="text-muted-foreground">
                        {row.original.ordered_at}
                        {row.original.waited_min > 60 && ` · ${row.original.waited_min}m`}
                    </span>
                </div>
            ),
        },
        ...extra,
    ]);

    const unscheduledColumns = useMemo(() => baseColumns([
        {
            id: 'actions', header: '',
            cell: ({ row }) => {
                const i = row.original;
                return (
                    <div className="flex flex-wrap justify-end gap-1.5">
                        {i.payment_gate ? (
                            <Badge variant="outline" className="text-[10px]">
                                Pay first — {formatCurrency(i.payment_gate.total)}
                            </Badge>
                        ) : can('B4.6.edit') && (
                            <>
                                <Button size="sm" onClick={() => openStart(i)}>
                                    <Play className="h-4 w-4" /> Start now
                                </Button>
                                <Button size="sm" variant="outline" onClick={() => openSchedule(i)}>Book slot</Button>
                            </>
                        )}
                    </div>
                );
            },
        },
    ]), [can]);

    const bookedColumns = useMemo(() => baseColumns([
        {
            accessorKey: 'scheduled_for', header: 'Slot',
            cell: ({ row }) => (
                <div className="flex flex-col text-xs">
                    <span className="font-medium">{row.original.scheduled_for}</span>
                    <span className="text-muted-foreground">
                        {[row.original.room, row.original.scheduled_by].filter(Boolean).join(' · ')}
                    </span>
                </div>
            ),
        },
        {
            id: 'actions', header: '',
            cell: ({ row }) => {
                const i = row.original;
                return (
                    <div className="flex flex-wrap justify-end gap-1.5">
                        {i.payment_gate ? (
                            <Badge variant="outline" className="text-[10px]">
                                Pay first — {formatCurrency(i.payment_gate.total)}
                            </Badge>
                        ) : can('B4.6.edit') && (
                            <Button size="sm" onClick={() => openStart(i)}>
                                <Play className="h-4 w-4" /> Start
                            </Button>
                        )}
                        {can('B4.6.edit') && (
                            <>
                                <Button size="sm" variant="outline" onClick={() => openSchedule(i)}>Rebook</Button>
                                <Button size="sm" variant="outline" onClick={() => setUnscheduleTarget(i)}>Drop</Button>
                            </>
                        )}
                    </div>
                );
            },
        },
    ]), [can]);

    const inProgressColumns = useMemo(() => baseColumns([
        {
            accessorKey: 'started_at', header: 'Started',
            cell: ({ row }) => (
                <div className="flex flex-col text-xs">
                    <span>{row.original.started_by}</span>
                    <span className="text-muted-foreground">
                        {[row.original.started_at, row.original.room].filter(Boolean).join(' · ')}
                    </span>
                </div>
            ),
        },
        {
            id: 'actions', header: '',
            cell: ({ row }) => can('B4.6.edit') && (
                <div className="flex justify-end">
                    <Button size="sm" onClick={() => openComplete(row.original)}>
                        <CircleCheck className="h-4 w-4" /> Complete
                    </Button>
                </div>
            ),
        },
    ]), [can]);

    // B4.8 — documented lines sit between "performed" and "signed":
    // the record is final, the second signature (Z-4) is pending.
    const signoffColumns = useMemo(() => baseColumns([
        {
            accessorKey: 'performed_at', header: 'Completed',
            cell: ({ row }) => (
                <div className="flex flex-col text-xs">
                    <span>{row.original.performed_by}</span>
                    <span className="text-muted-foreground">
                        {[row.original.performed_at, row.original.room].filter(Boolean).join(' · ')}
                    </span>
                </div>
            ),
        },
        {
            id: 'actions', header: '',
            cell: ({ row }) => (can('B4.8.view') || can('B4.9.view')) && (
                <div className="flex justify-end gap-1.5">
                    {can('B4.9.view') && (
                        <Button size="sm" variant="outline" asChild>
                            <a href={url(`procedure-room/items/${row.original.id}/sheet`)} target="_blank" rel="noreferrer">
                                <Printer className="h-4 w-4" /> Sheet
                            </a>
                        </Button>
                    )}
                    {can('B4.8.view') && (
                        <Button size="sm" variant="outline" asChild>
                            <Link href={url(`procedure-room/items/${row.original.id}/record`)}>
                                <FileSignature className="h-4 w-4" /> Review & sign
                            </Link>
                        </Button>
                    )}
                </div>
            ),
        },
    ]), [can]);

    const doneColumns = useMemo(() => baseColumns([
        {
            accessorKey: 'performed_at', header: 'Completed',
            cell: ({ row }) => (
                <div className="flex flex-col text-xs">
                    <span>{row.original.performed_by}</span>
                    <span className="text-muted-foreground">
                        {[row.original.performed_at, row.original.room].filter(Boolean).join(' · ')}
                    </span>
                    {row.original.perform_note && (
                        <span className="mt-0.5 italic text-muted-foreground">“{row.original.perform_note}”</span>
                    )}
                    {/* B4.10 — the usage receipt reads back on the row. */}
                    {row.original.usages?.length > 0 && (
                        <span className="mt-0.5 text-[10px] text-muted-foreground">
                            used: {row.original.usages.map((u) => `${u.qty_used} ${u.drug}`).join(' · ')}
                            {row.original.usages.some((u) => u.stock_short) && (
                                <Badge variant="warning" className="ml-1 px-1 text-[9px]">stock short</Badge>
                            )}
                        </span>
                    )}
                </div>
            ),
        },
        {
            id: 'actions', header: '',
            cell: ({ row }) => {
                const i = row.original;
                return (
                    <div className="flex flex-wrap justify-end gap-1.5">
                        {can('B4.9.view') && (
                            <Button size="sm" variant="outline" asChild>
                                <a href={url(`procedure-room/items/${i.id}/sheet`)} target="_blank" rel="noreferrer">
                                    <Printer className="h-4 w-4" /> Sheet
                                </a>
                            </Button>
                        )}
                        {i.status === 'approved' && i.record?.approved && can('B4.9.view') && (
                            <Button size="sm" variant="outline" asChild>
                                <a href={url(`procedure-room/records/${i.record.id}/print`)} target="_blank" rel="noreferrer">
                                    <Printer className="h-4 w-4" /> Print
                                </a>
                            </Button>
                        )}
                        {i.status === 'done' && can('B4.8.view') && (
                            <Button size="sm" variant="outline" asChild>
                                <Link href={url(`procedure-room/items/${i.id}/record`)}>
                                    <FileSignature className="h-4 w-4" /> {i.record ? 'Op note' : 'Write op note'}
                                </Link>
                            </Button>
                        )}
                    </div>
                );
            },
        },
    ]), [can]);

    const laneProps = (title, rows, columns, empty) => (
        <Section title={`${title} (${rows.length})`}>
            {rows.length === 0 ? (
                <p className="text-sm text-muted-foreground">{empty}</p>
            ) : (
                <DataTable columns={columns} data={rows} pageSize={8}
                    searchPlaceholder="Search patient or procedure…" />
            )}
        </Section>
    );

    const consentFields = (i) => i?.consent_required && (
        <div className="space-y-2">
            <label className="flex items-center gap-2 text-sm">
                <input
                    type="checkbox"
                    checked={consent.obtained}
                    onChange={(e) => setConsent({ ...consent, obtained: e.target.checked })}
                    className="h-4 w-4 rounded border-input"
                />
                Patient consent obtained and on file
            </label>
            <FormField label="Consent note" hint="Optional — form ref, witness, verbal consent">
                <input
                    value={consent.note}
                    onChange={(e) => setConsent({ ...consent, note: e.target.value })}
                    maxLength={300}
                    className="h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm"
                />
            </FormField>
            {/* B4.11 — attach the scanned signed form (posts
                immediately; the flag + note ride the dialog submit). */}
            {can('B4.11.create') && (
                <div className="space-y-1.5">
                    <div className="flex items-center gap-2">
                        <input type="file" multiple accept=".jpg,.jpeg,.png,.webp,.pdf"
                            onChange={(e) => setDocFiles(Array.from(e.target.files ?? []))}
                            className="w-full text-xs file:mr-2 file:rounded file:border-0 file:bg-teal-50 file:px-2 file:py-1 file:text-xs file:text-teal-700" />
                        <Button type="button" size="sm" variant="outline" className="h-8 text-xs"
                            disabled={docFiles.length === 0 || docUploading}
                            onClick={() => uploadDocs(i.id)}>
                            <Upload className="h-3.5 w-3.5" />
                            Attach{docFiles.length > 1 ? ` (${docFiles.length})` : ''}
                        </Button>
                    </div>
                    <p className="text-[10px] text-muted-foreground">
                        {i.consent_docs > 0 ? `${i.consent_docs} scan${i.consent_docs === 1 ? '' : 's'} on file · ` : ''}
                        Scans are supporting evidence — the flag above is the attestation.
                    </p>
                </div>
            )}
        </div>
    );

    return (
        <AppLayout
            title="Procedure room"
            description={`${stats.unscheduled} to schedule · ${stats.booked} booked · ${stats.in_progress} in progress · ${stats.awaiting_signoff ?? 0} awaiting sign-off · ${stats.done_today} done today.`}
            breadcrumbs={[{ label: 'Procedures' }, { label: 'Room worklist' }]}
        >
            <div className="mb-4 flex flex-wrap items-center justify-between gap-4">
                <div className="grid flex-1 grid-cols-2 gap-4 md:grid-cols-4">
                    <StatCard title="To schedule" value={stats.unscheduled} icon={Scissors} />
                    <StatCard title="Booked" value={stats.booked} icon={CalendarClock} />
                    <StatCard title="In progress" value={stats.in_progress} icon={DoorOpen} />
                    <StatCard title="Awaiting sign-off" value={stats.awaiting_signoff ?? 0} icon={FileSignature} />
                    <StatCard title="Done today" value={stats.done_today} icon={CircleCheck} />
                </div>
                <div className="flex items-center gap-2">
                    <SearchableSelect
                        value={filters.room ?? ''}
                        onChange={(v) => applyFilter('room', v)}
                        placeholder="All rooms"
                        options={roomOptions}
                        className="w-44 bg-white"
                    />
                    <DateRangePicker
                        value={{ from: filters.from, to: filters.to }}
                        onChange={applyRange}
                        placeholder="Booked lane dates"
                    />
                </div>
            </div>

            <div className="grid grid-cols-1 gap-6 xl:grid-cols-2">
                {laneProps('To schedule', lanes.unscheduled, unscheduledColumns,
                    'Nothing waiting — procedure orders land here.')}
                {laneProps('Booked', lanes.booked, bookedColumns, 'No procedures on the book.')}
                {laneProps('In progress', lanes.in_progress, inProgressColumns,
                    'No procedures running right now.')}
                {laneProps('Awaiting sign-off', lanes.awaiting_signoff ?? [], signoffColumns,
                    'No submitted records waiting for a signature.')}
                {laneProps('Done today', lanes.done_today, doneColumns,
                    'Nothing completed yet today.')}
            </div>

            {/* B4.6 — book / rebook a slot */}
            <Dialog open={!!scheduleTarget} onOpenChange={(v) => !v && setScheduleTarget(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{scheduleTarget?.status === 'scheduled' ? 'Rebook' : 'Book'} — {scheduleTarget?.procedure}</DialogTitle>
                        <DialogDescription>
                            {scheduleTarget?.patient?.name} · {scheduleTarget?.patient?.mrn}
                            {scheduleTarget?.site ? ` · ${scheduleTarget.site}` : ''}
                            {scheduleTarget?.anesthesia ? ` · ${scheduleTarget.anesthesia} anaesthesia` : ''}
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Slot" required hint="Date + time the procedure is booked for">
                        <input
                            type="datetime-local"
                            value={slot}
                            onChange={(e) => setSlot(e.target.value)}
                            className="h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm"
                        />
                    </FormField>
                    <FormField label="Room"
                        hint={scheduleTarget?.theatre
                            ? 'Theatre case — books a theatre (or a procedure room); slot overlaps are refused'
                            : 'Optional — procedure/treatment rooms; slot overlaps are refused'}>
                        <SearchableSelect
                            value={roomId === '' ? '' : String(roomId)}
                            onChange={(v) => setRoomId(v === '' ? '' : Number(v))}
                            placeholder="No room"
                            options={roomsFor(scheduleTarget).map((r) => [String(r.id), `${r.name} (${r.room_type})`])}
                            className="w-full bg-white"
                        />
                    </FormField>
                    {consentFields(scheduleTarget)}
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setScheduleTarget(null)}>Cancel</Button>
                        <Button disabled={!slot} onClick={submitSchedule}>
                            <CalendarClock className="h-4 w-4" /> Confirm slot
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* B4.6 — drop a booking */}
            <Dialog open={!!unscheduleTarget} onOpenChange={(v) => !v && setUnscheduleTarget(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Drop slot — {unscheduleTarget?.procedure}</DialogTitle>
                        <DialogDescription>
                            {unscheduleTarget?.patient?.name} · booked {unscheduleTarget?.scheduled_for}
                            {' '}— the procedure returns to the unscheduled lane.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Reason" hint="Optional — audited either way">
                        <input
                            value={dropReason}
                            onChange={(e) => setDropReason(e.target.value)}
                            maxLength={300}
                            className="h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm"
                        />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setUnscheduleTarget(null)}>Cancel</Button>
                        <Button variant="destructive" onClick={submitUnschedule}>Drop slot</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* B4.6 — start (consent gates a consent-required line) */}
            <Dialog open={!!startTarget} onOpenChange={(v) => !v && setStartTarget(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Start — {startTarget?.procedure}</DialogTitle>
                        <DialogDescription>
                            {startTarget?.patient?.name} · {startTarget?.patient?.mrn}
                            {startTarget?.site ? ` · ${startTarget.site}` : ''}
                            {startTarget?.room ? ` · ${startTarget.room}` : ' · unbooked — an implicit slot is stamped'}
                            {startTarget?.consent_required && !startTarget?.consent_obtained
                                && ' · consent is required before starting'}
                        </DialogDescription>
                    </DialogHeader>
                    {consentFields(startTarget)}
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setStartTarget(null)}>Cancel</Button>
                        <Button onClick={submitStart}
                            disabled={startTarget?.consent_required && !consent.obtained && !startTarget?.consent_obtained}>
                            <Play className="h-4 w-4" /> Start procedure
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* B4.6 — complete */}
            <Dialog open={!!completeTarget} onOpenChange={(v) => !v && setCompleteTarget(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Complete — {completeTarget?.procedure}</DialogTitle>
                        <DialogDescription>
                            {completeTarget?.patient?.name} · {completeTarget?.patient?.mrn} — the outcome
                            note lands on the consult chart.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Outcome / completion note" hint="How it went, findings, instructions — optional">
                        <input
                            value={performNote}
                            onChange={(e) => setPerformNote(e.target.value)}
                            maxLength={500}
                            className="h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm"
                        />
                    </FormField>

                    {/* B4.10 — materials used: kit lines prefilled, FEFO
                        draws by default, ad-hoc consumables addable,
                        manual batch override with a mandatory reason. */}
                    <div className="space-y-2 rounded-md border border-dashed border-input p-3">
                        <div className="flex items-center justify-between">
                            <span className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                <PackagePlus className="mr-1 inline h-3.5 w-3.5" />
                                Materials used — deducts from stock
                            </span>
                            {can('B4.10.edit') && consumableOptions.length > 0 && (
                                <Button type="button" size="sm" variant="outline" className="h-7 text-xs" onClick={addMat}>
                                    + Add line
                                </Button>
                            )}
                        </div>
                        {materials.length === 0 ? (
                            <p className="text-xs text-muted-foreground">
                                No kit on this procedure — add lines for anything consumed, or leave empty.
                            </p>
                        ) : (
                            <div className="space-y-2">
                                {materials.map((m, i) => (
                                    <div key={i} className="space-y-1.5 rounded border bg-muted/20 p-2">
                                        <div className="flex items-center gap-2">
                                            {m.label ? (
                                                <span className="flex-1 text-sm font-medium">
                                                    {m.label}
                                                    {m.required && (
                                                        <Badge variant="outline" className="ml-1.5 px-1 text-[9px]">kit required</Badge>
                                                    )}
                                                </span>
                                            ) : (
                                                <SearchableSelect
                                                    className="h-8 flex-1 text-xs"
                                                    value={m.drug_id === '' ? '' : String(m.drug_id)}
                                                    onChange={(v) => {
                                                        const o = consumableOptions.find((x) => String(x.value) === String(v));
                                                        setMat(i, { drug_id: o?.value ?? '', label: o?.label ?? '' });
                                                    }}
                                                    placeholder="Pick consumable…"
                                                    options={consumableOptions}
                                                />
                                            )}
                                            <input
                                                type="number" min="0" step="any"
                                                value={m.qty_used}
                                                onChange={(e) => setMat(i, { qty_used: e.target.value })}
                                                className="h-8 w-20 rounded-md border border-input bg-white px-2 text-right text-sm shadow-sm"
                                            />
                                            {m.unit && <span className="w-10 text-xs text-muted-foreground">{m.unit}</span>}
                                            <button type="button" onClick={() => removeMat(i)}
                                                className="text-muted-foreground hover:text-red-600">
                                                <Trash2 className="h-3.5 w-3.5" />
                                            </button>
                                        </div>
                                        {m.drug_id !== '' && (
                                            <div className="flex items-center gap-2">
                                                <label className="flex items-center gap-1.5 text-[11px] text-muted-foreground">
                                                    <input
                                                        type="checkbox"
                                                        checked={m.manual}
                                                        onChange={(e) => {
                                                            setMat(i, { manual: e.target.checked, batch_id: '', pick_reason: '' });
                                                            if (e.target.checked) loadBatches(completeTarget, m.drug_id);
                                                        }}
                                                        className="h-3 w-3 rounded border-input"
                                                    />
                                                    pick batch manually (FEFO bypass)
                                                </label>
                                                {m.manual && (
                                                    <>
                                                        <select
                                                            value={m.batch_id}
                                                            onChange={(e) => setMat(i, { batch_id: e.target.value })}
                                                            className="h-7 flex-1 rounded-md border border-input bg-white px-1.5 text-xs"
                                                        >
                                                            <option value="">— batch —</option>
                                                            {(batchFeeds[m.drug_id]?.batches ?? []).map((b) => (
                                                                <option key={b.id} value={b.id} disabled={!b.issuable}>
                                                                    {b.batch_no} · {b.qty} on hand{b.expires_at ? ` · exp ${b.expires_at}` : ''}
                                                                    {!b.issuable ? ' (not issuable)' : ''}
                                                                </option>
                                                            ))}
                                                        </select>
                                                        <input
                                                            value={m.pick_reason}
                                                            onChange={(e) => setMat(i, { pick_reason: e.target.value })}
                                                            placeholder="reason (required)"
                                                            maxLength={200}
                                                            className="h-7 flex-1 rounded-md border border-input bg-white px-2 text-xs"
                                                        />
                                                    </>
                                                )}
                                            </div>
                                        )}
                                    </div>
                                ))}
                            </div>
                        )}
                        {materials.length > 0 && (
                            <p className="flex items-center gap-1 text-[10px] text-muted-foreground">
                                <TriangleAlert className="h-3 w-3" />
                                FEFO draws first-expiring batches; short stock borrows on an allow-negative store or flags stock_short.
                            </p>
                        )}
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setCompleteTarget(null)}>Cancel</Button>
                        <Button onClick={submitComplete}>
                            <CircleCheck className="h-4 w-4" /> Mark done
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
