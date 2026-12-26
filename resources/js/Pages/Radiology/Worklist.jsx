import { useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import {
    Baby,
    CalendarClock,
    CircleCheck,
    ClipboardCheck,
    ExternalLink,
    FileText,
    FlaskConical,
    Play,
    Radiation,
    ScanLine,
    Signature,
    Syringe,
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
import { Checkbox, DatePicker, DateRangePicker, Input } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatCurrency } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';


const PRIORITY_VARIANT = { stat: 'destructive', urgent: 'warning', routine: 'outline' };
const STATUS_LABEL = {
    ordered: 'Unscheduled', scheduled: 'Booked', performed: 'Awaiting report',
    reported: 'Awaiting approval', approved: 'Approved', cancelled: 'Cancelled',
};
const STATUS_VARIANT = {
    ordered: 'outline', scheduled: 'warning', performed: 'warning',
    reported: 'outline', approved: 'success', cancelled: 'destructive',
};


function SafetyFlags({ item }) {
    return (
        <span className="inline-flex items-center gap-1">
            {item.contrast_flag && (
                <Badge variant="warning" className="px-1 text-[9px]" title="Contrast allergy flag — check before dosing">
                    <Syringe className="h-2.5 w-2.5" /> CONTRAST
                </Badge>
            )}
            {item.pregnancy_flag && (
                <Badge variant="destructive" className="px-1 text-[9px]" title="Pregnancy flag on an ionizing study">
                    <Baby className="h-2.5 w-2.5" /> PREG
                </Badge>
            )}
            {!item.contrast_flag && !item.pregnancy_flag && item.uses_contrast && (
                <span className="text-[10px] text-muted-foreground">contrast study</span>
            )}
        </span>
    );
}

/** B7.1 — the radiology desk: studies flowing to perform → performed →
 *  dictated → approved. Consultation requests arrive ready — the
 *  visit's appointment IS the booking, so the desk performs them
 *  directly (B7.2); the book/drop verbs remain for the booked lane
 *  and the separate walk-in page. The radiologist dictates and the
 *  approver signs (B7.3). */
export default function Worklist({ lanes, stats, filters, modalityOptions, roomOptions = [], agentOptions = [] }) {
        const { can } = usePermissions();

    const [scheduleTarget, setScheduleTarget] = useState(null);
    const [slot, setSlot] = useState('');
    const [roomId, setRoomId] = useState('');
    const [unscheduleTarget, setUnscheduleTarget] = useState(null);
    const [dropReason, setDropReason] = useState('');
    const [performTarget, setPerformTarget] = useState(null);
    const [performNote, setPerformNote] = useState('');
    const [checklistTarget, setChecklistTarget] = useState(null);
    const [checklist, setChecklist] = useState({ allergy: false, renal: false, consent: false, agent_id: '', dose: '', notes: '' });




    const applyFilter = (key, value) => router.get(
        url('radiology'),
        { ...filters, [key]: value || undefined },
        { preserveState: true, preserveScroll: true });

    const applyRange = ({ from, to }) => router.get(
        url('radiology'),
        { ...filters, from: from || undefined, to: to || undefined },
        { preserveState: true, preserveScroll: true });

    const openSchedule = (item) => {
        setScheduleTarget(item);
        setSlot(item.scheduled_for ?? '');
        setRoomId(item.room_id ?? '');
    };
    const submitSchedule = () => router.post(
        url(`radiology/items/${scheduleTarget.id}/schedule`),
        { scheduled_for: slot, room_id: roomId || undefined },
        { preserveScroll: true, onSuccess: () => setScheduleTarget(null) });

    // Rooms this study can take: its modality's rooms + shared ones.
    const roomsFor = (item) => roomOptions.filter(
        (r) => r.modality_id === null || r.modality_id === item?.modality_id);

    const openChecklist = (item) => {
        setChecklistTarget(item);
        setChecklist({
            allergy: item.checklist?.allergy ?? false,
            renal: item.checklist?.renal ?? false,
            consent: item.checklist?.consent ?? false,
            // A7.5 — the recorded pick, else the study's default agent.
            agent_id: item.checklist?.agent_id ?? item.checklist?.default_agent_id ?? '',
            dose: item.checklist?.dose ?? item.checklist?.default_dose ?? '',
            notes: item.checklist?.notes ?? '',
        });
    };
    const submitChecklist = () => router.post(
        url(`radiology/items/${checklistTarget.id}/contrast-checklist`),
        {
            allergy_checked: checklist.allergy,
            renal_function_checked: checklist.renal,
            consent_obtained: checklist.consent,
            contrast_agent_id: checklist.agent_id || null,
            dose: checklist.dose || null,
            notes: checklist.notes || null,
        },
        { preserveScroll: true, onSuccess: () => setChecklistTarget(null) });

    const submitUnschedule = () => router.post(
        url(`radiology/items/${unscheduleTarget.id}/unschedule`),
        { reason: dropReason || null },
        { preserveScroll: true, onSuccess: () => { setUnscheduleTarget(null); setDropReason(''); } });

    const submitPerform = () => router.post(
        url(`radiology/items/${performTarget.id}/perform`),
        { perform_note: performNote || null },
        { preserveScroll: true, onSuccess: () => { setPerformTarget(null); setPerformNote(''); } });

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

    const studyCell = (i) => (
        <div className="flex flex-col">
            <span className="font-medium">
                {i.study}{i.side ? ` (${i.side})` : ''}
                {i.priority !== 'routine' && (
                    <Badge variant={PRIORITY_VARIANT[i.priority]} className="ml-1.5 px-1 text-[9px]">
                        {i.priority?.toUpperCase()}
                    </Badge>
                )}
            </span>
            <span className="text-xs text-muted-foreground">
                {i.modality}{i.region ? ` · ${i.region}` : ''}{i.code ? ` · ${i.code}` : ''}
            </span>
            <span className="mt-0.5"><SafetyFlags item={i} /></span>
            {i.payment_gate && (
                <Badge variant="warning" className="mt-0.5 px-1 text-[9px]">
                    AWAITING PAYMENT — {i.payment_gate.invoice}
                </Badge>
            )}
            {i.pacs_url && (
                <a href={i.pacs_url} target="_blank" rel="noreferrer"
                    className="mt-0.5 inline-flex items-center gap-1 text-[10px] text-teal-700 hover:underline">
                    <ExternalLink className="h-2.5 w-2.5" /> PACS {i.pacs_study_uid ? `· ${i.pacs_study_uid.slice(0, 18)}…` : ''}
                </a>
            )}
        </div>
    );

    const baseColumns = (extra) => ([
        { accessorKey: 'patient', header: 'Patient', cell: ({ row }) => patientCell(row.original.patient) },
        { accessorKey: 'study', header: 'Study', cell: ({ row }) => studyCell(row.original) },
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

    const deskColumns = useMemo(() => baseColumns([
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
                        ) : (
                            <>
                                {can('B7.2.edit') && i.uses_contrast && (
                                    <Button size="sm" variant={i.checklist?.complete ? 'outline' : 'default'}
                                        title="Contrast pre-checklist (gates performing)"
                                        onClick={() => openChecklist(i)}>
                                        <ClipboardCheck className="h-4 w-4" />
                                        {i.checklist?.complete ? 'Checklist ✓' : 'Checklist'}
                                    </Button>
                                )}
                                {can('B7.2.edit') && (
                                    <Button size="sm" onClick={() => setPerformTarget(i)}
                                        variant={i.uses_contrast && !i.checklist?.complete ? 'outline' : 'default'}
                                        title={i.uses_contrast && !i.checklist?.complete ? 'Pre-checklist required first' : ''}>
                                        <Play className="h-4 w-4" /> Perform
                                    </Button>
                                )}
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
                    <span className="text-muted-foreground">{row.original.scheduled_by}</span>
                </div>
            ),
        },
        {
            id: 'actions', header: '',
            cell: ({ row }) => {
                const i = row.original;
                return (
                    <div className="flex flex-wrap justify-end gap-1.5">
                        {can('B7.2.edit') && i.uses_contrast && !i.checklist?.complete && (
                            <Button size="sm" variant="default"
                                title="Contrast pre-checklist required before performing"
                                onClick={() => openChecklist(i)}>
                                <ClipboardCheck className="h-4 w-4" /> Checklist
                            </Button>
                        )}
                        {i.payment_gate ? (
                            <Badge variant="outline" className="text-[10px]">
                                Pay first — {formatCurrency(i.payment_gate.total)}
                            </Badge>
                        ) : can('B7.2.edit') && (
                            <Button size="sm" onClick={() => setPerformTarget(i)}
                                variant={i.uses_contrast && !i.checklist?.complete ? 'outline' : 'default'}
                                title={i.uses_contrast && !i.checklist?.complete ? 'Pre-checklist required first' : ''}>
                                <Play className="h-4 w-4" /> Perform
                            </Button>
                        )}
                        {can('B7.2.edit') && (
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

    const dictationColumns = useMemo(() => baseColumns([
        {
            accessorKey: 'performed_at', header: 'Performed',
            cell: ({ row }) => (
                <div className="flex flex-col text-xs">
                    <span>{row.original.performed_by}</span>
                    <span className="text-muted-foreground">{row.original.performed_at}</span>
                </div>
            ),
        },
        {
            id: 'actions', header: '',
            cell: ({ row }) => can('B7.3.view') && (
                <div className="flex justify-end">
                    <Button size="sm" variant="outline" asChild>
                        <Link href={url(`radiology/items/${row.original.id}/report`)}>
                            <FileText className="h-4 w-4" /> Dictate
                        </Link>
                    </Button>
                </div>
            ),
        },
    ]), [can]);

    const approvalColumns = useMemo(() => baseColumns([
        {
            accessorKey: 'report', header: 'Report',
            cell: ({ row }) => {
                const r = row.original.report;
                return r ? (
                    <div className="flex flex-col text-xs">
                        <span>v{r.version} · {r.status}</span>
                        <span className="text-muted-foreground">{r.reported_by} · {r.reported_at}</span>
                    </div>
                ) : '—';
            },
        },
        {
            id: 'actions', header: '',
            cell: ({ row }) => can('B7.3.view') && (
                <div className="flex justify-end">
                    <Button size="sm" asChild>
                        <Link href={url(`radiology/items/${row.original.id}/report`)}>
                            <Signature className="h-4 w-4" /> Review
                        </Link>
                    </Button>
                </div>
            ),
        },
    ]), [can]);

    const doneColumns = useMemo(() => baseColumns([
        {
            accessorKey: 'status', header: 'Status',
            cell: ({ row }) => (
                <Badge variant={STATUS_VARIANT[row.original.status] ?? 'outline'}>
                    {STATUS_LABEL[row.original.status]}
                </Badge>
            ),
        },
        {
            id: 'actions', header: '',
            cell: ({ row }) => can('B7.3.view') && (
                <div className="flex justify-end">
                    <Button size="sm" variant="outline" asChild>
                        <Link href={url(`radiology/items/${row.original.id}/report`)}>Open</Link>
                    </Button>
                </div>
            ),
        },
    ]), [can]);

    const laneProps = (title, rows, columns, empty) => (
        <Section title={`${title} (${rows.length})`}>
            {rows.length === 0 ? (
                <p className="text-sm text-muted-foreground">{empty}</p>
            ) : (
                <DataTable columns={columns} data={rows} pageSize={8}
                    searchPlaceholder="Search patient or study…" />
            )}
        </Section>
    );

    return (
        <AppLayout
            title="Radiology worklist"
            description={`${stats.unscheduled} to perform · ${stats.booked} booked · ${stats.awaiting_report} to report · ${stats.awaiting_approval} to approve.`}
            breadcrumbs={[{ label: 'Radiology' }, { label: 'Worklist' }]}
        >



            <div className="mb-4 flex flex-wrap items-center justify-between gap-4">
                <div className="grid flex-1 grid-cols-2 gap-4 md:grid-cols-5">
                    <StatCard title="To perform" value={stats.unscheduled} icon={Radiation} />
                    <StatCard title="Booked" value={stats.booked} icon={CalendarClock} />
                    <StatCard title="Awaiting report" value={stats.awaiting_report} icon={FileText} />
                    <StatCard title="Awaiting approval" value={stats.awaiting_approval} icon={Signature} />
                    <StatCard title="Approved today" value={stats.approved_today} icon={CircleCheck} />
                </div>
                <div className="flex items-center gap-2">
                    <SearchableSelect
                        value={filters.modality ?? ''}
                        onChange={(v) => applyFilter('modality', v)}
                        placeholder="All modalities"
                        options={modalityOptions}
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
                {laneProps('To perform', lanes.unscheduled, deskColumns,
                    'Nothing waiting — consult studies land here ready to run.')}
                {laneProps('Booked', lanes.booked, bookedColumns, 'No studies on the book.')}
                {laneProps('Awaiting report', lanes.awaiting_report, dictationColumns,
                    'No performed studies waiting on dictation.')}
                {laneProps('Awaiting approval', lanes.awaiting_approval, approvalColumns,
                    'No submitted reports waiting on a signature.')}
            </div>
            <div className="mt-6">
                {laneProps('Approved today', lanes.approved_today, doneColumns, 'Nothing approved yet today.')}
            </div>

            {/* B7.2 — book / rebook */}
            <Dialog open={!!scheduleTarget} onOpenChange={(v) => !v && setScheduleTarget(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{scheduleTarget?.status === 'scheduled' ? 'Rebook' : 'Book'} — {scheduleTarget?.study}</DialogTitle>
                        <DialogDescription>
                            {scheduleTarget?.patient?.name} · {scheduleTarget?.patient?.mrn} · {scheduleTarget?.modality}
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Slot" required hint="Date + time the study is booked for">
                        <div className="flex gap-2">
                            <DatePicker
                                value={slot.split('T')[0] ?? ''}
                                onChange={(d) => setSlot(d ? `${d}T${slot.split('T')[1]?.slice(0, 5) ?? '09:00'}` : '')}
                            />
                            <Input
                                type="time"
                                value={slot.split('T')[1]?.slice(0, 5) ?? ''}
                                onChange={(e) => setSlot(slot.split('T')[0] ? `${slot.split('T')[0]}T${e.target.value}` : slot)}
                                className="w-28"
                            />
                        </div>
                    </FormField>
                    <FormField label="Room" hint="Optional — modality-bound or shared rooms; slot overlaps are refused">
                        <SearchableSelect
                            value={roomId === '' ? '' : String(roomId)}
                            onChange={(v) => setRoomId(v === '' ? '' : Number(v))}
                            placeholder="No room"
                            options={roomsFor(scheduleTarget).map((r) => [String(r.id), `${r.name}${r.modality ? ` (${r.modality})` : ''}`])}
                            className="w-full bg-white"
                        />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setScheduleTarget(null)}>Cancel</Button>
                        <Button disabled={!slot} onClick={submitSchedule}>
                            <CalendarClock className="h-4 w-4" /> Confirm slot
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* B7.2 — drop a booking */}
            <Dialog open={!!unscheduleTarget} onOpenChange={(v) => !v && setUnscheduleTarget(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Drop slot — {unscheduleTarget?.study}</DialogTitle>
                        <DialogDescription>
                            {unscheduleTarget?.patient?.name} · booked {unscheduleTarget?.scheduled_for}
                            {' '}— the study returns to the to-perform lane.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Reason" hint="Optional — audited either way">
                        <Input
                            value={dropReason}
                            onChange={(e) => setDropReason(e.target.value)}
                            maxLength={300}
                        />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setUnscheduleTarget(null)}>Cancel</Button>
                        <Button variant="destructive" onClick={submitUnschedule}>Drop slot</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* B7.2 — perform */}
            <Dialog open={!!performTarget} onOpenChange={(v) => !v && setPerformTarget(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Perform — {performTarget?.study}</DialogTitle>
                        <DialogDescription>
                            {performTarget?.patient?.name} · {performTarget?.patient?.mrn}
                            {performTarget?.contrast_flag && ' · ⚠ contrast allergy flag'}
                            {performTarget?.pregnancy_flag && ' · ⚠ pregnancy flag'}
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Perform note" hint="Protocol, views, contrast given — optional">
                        <Input
                            value={performNote}
                            onChange={(e) => setPerformNote(e.target.value)}
                            maxLength={300}
                        />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setPerformTarget(null)}>Cancel</Button>
                        <Button onClick={submitPerform}>
                            <ScanLine className="h-4 w-4" /> Mark performed
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Phase-2 — contrast pre-checklist (gates perform) */}
            <Dialog open={!!checklistTarget} onOpenChange={(v) => !v && setChecklistTarget(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Contrast pre-checklist — {checklistTarget?.study}</DialogTitle>
                        <DialogDescription>
                            {checklistTarget?.patient?.name} · {checklistTarget?.patient?.mrn} — all three
                            gates must be verified before the study can be performed.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-2">
                        {[
                            ['allergy', 'Contrast allergy history screened'],
                            ['renal', 'Renal function reviewed (eGFR / creatinine)'],
                            ['consent', 'Contrast consent obtained'],
                        ].map(([key, label]) => (
                            <label key={key} className="flex items-center gap-2 text-sm">
                                <Checkbox
                                    checked={checklist[key]}
                                    onChange={(e) => setChecklist({ ...checklist, [key]: e.target.checked })}
                                />
                                {label}
                            </label>
                        ))}
                    </div>
                    <div className="grid grid-cols-2 gap-3">
                        <FormField label="Agent administered" hint="A7.5 — what's actually injected">
                            <SearchableSelect
                                value={checklist.agent_id}
                                onChange={(v) => {
                                    const agent = agentOptions.find((a) => String(a.id) === String(v));
                                    setChecklist({
                                        ...checklist, agent_id: v,
                                        dose: checklist.dose || agent?.default_dose || '',
                                    });
                                }}
                                options={agentOptions.map((a) => ({ value: a.id, label: a.name }))}
                                placeholder="— agent —" />
                        </FormField>
                        <FormField label="Dose" hint="e.g. 100 mL IV">
                            <Input value={checklist.dose} maxLength={60}
                                onChange={(e) => setChecklist({ ...checklist, dose: e.target.value })} />
                        </FormField>
                    </div>
                    <FormField label="Notes" hint="Optional — e.g. eGFR value, consent form ref">
                        <Input
                            value={checklist.notes}
                            onChange={(e) => setChecklist({ ...checklist, notes: e.target.value })}
                            maxLength={500}
                        />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setChecklistTarget(null)}>Cancel</Button>
                        <Button onClick={submitChecklist}>
                            <ClipboardCheck className="h-4 w-4" /> Save checklist
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
