import { useState } from 'react';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import {
    ArrowRight,
    BellRing,
    CheckCircle2,
    DoorOpen,
    Flag,
    HeartPulse,
    Hourglass,
    Megaphone,
    NotebookPen,
    PhoneOff,
    Play,
    RotateCcw,
    Stethoscope,
    Syringe,
    Undo2,
} from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { PriorityBadge } from '@/src/components/scheduling';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/src/components/ui/dialogs';
import { FormField } from '@/src/components/ui/forms';
import { Textarea } from '@/src/components/ui/inputs';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/src/components/ui/tooltips';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDate } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const selectClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-sm transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50';

const TYPE_VARIANTS = { appointment: 'secondary', walk_in: 'info', emergency: 'destructive' };

function Section({ title, children, className }) {
    return (
        <section className={cn('rounded-lg border bg-white p-6 shadow-sm', className)}>
            <h2 className="mb-4 text-sm font-semibold">{title}</h2>
            {children}
        </section>
    );
}

function PatientLine({ patient, visitNumber }) {
    return (
        <>
            <div className="mt-1 text-sm font-medium">{patient?.name ?? '—'}</div>
            <div className="text-xs text-muted-foreground">
                {visitNumber} · {patient?.mrn}
                {patient?.sex ? ` · ${patient.sex}` : ''}
                {patient?.age ? ` · ${patient.age}` : ''}
            </div>
        </>
    );
}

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
            <PatientLine patient={token.patient} visitNumber={token.visit_number} />
            {token.complaint && (
                <div className="mt-1 text-xs italic text-muted-foreground">“{token.complaint}”</div>
            )}
            <div className="mt-1 text-xs text-muted-foreground">
                {token.called_at ? `called ${token.called_at}` : ''}
                {token.started_at ? ` · in since ${token.started_at}` : ''}
                {token.recall_count > 0 ? ` · ×${token.recall_count} recalls` : ''}
            </div>
            {children && <div className="mt-3 flex flex-wrap gap-2">{children}</div>}
        </div>
    );
}

/** B3.4 — the triage lane: the nurse's queue. Call the next arrival,
 *  start the assessment, park no-answers, and send the patient on to
 *  the doctor's queue with routing + a handoff note. */
export default function Triage({ waiting, called, inService, noAnswer, sentToday, stats, doctorOptions }) {
    const { flash, errors } = usePage().props;
    const { can } = usePermissions();
    const [sending, setSending] = useState(null);
    const [leaving, setLeaving] = useState(null);
    const [assessing, setAssessing] = useState(null);

    const sendForm = useForm({ doctor_profile_id: '', triage_notes: '' });
    const leftForm = useForm({ reason: '' });
    const assessForm = useForm({ priority: 'routine', priority_note: '' });

    const act = (token, action) =>
        router.post(url(`visits/triage/tokens/${token.id}/${action}`), {}, { preserveScroll: true });

    const callNext = () =>
        router.post(url('visits/triage/call-next'), {}, { preserveScroll: true });

    const submitSend = () =>
        sendForm.post(url(`visits/triage/tokens/${sending.id}/send-to-doctor`), {
            preserveScroll: true,
            onSuccess: () => { setSending(null); sendForm.reset(); },
        });

    const submitLeft = () =>
        leftForm.patch(url(`visits/triage/tokens/${leaving.id}/left`), {
            preserveScroll: true,
            onSuccess: () => { setLeaving(null); leftForm.reset(); },
        });

    const openAssess = (t) => {
        setAssessing(t);
        assessForm.setData({
            priority: t.priority ?? 'routine',
            priority_note: t.priority_note ?? '',
        });
    };

    const submitAssess = () =>
        assessForm.post(url(`visits/triage/visits/${assessing.visit_id}/priority`), {
            preserveScroll: true,
            onSuccess: () => { setAssessing(null); assessForm.reset(); },
        });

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
                        <span className="text-xs text-muted-foreground">
                            {p.mrn}{p.sex ? ` · ${p.sex}` : ''}{p.age ? ` · ${p.age}` : ''}
                        </span>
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
            cell: ({ getValue }) => getValue()
                ? <PriorityBadge priority={getValue()} />
                : <span className="text-xs text-muted-foreground">unassessed</span>,
        },
        { accessorKey: 'doctor', header: 'Doctor', cell: ({ getValue }) => getValue() ?? '—' },
        { accessorKey: 'waited_min', header: 'Waiting', cell: ({ getValue }) => `${getValue()} min` },
        {
            accessorKey: 'complaint',
            header: 'Complaint',
            cell: ({ getValue }) => <span className="text-xs italic text-muted-foreground">{getValue() ?? '—'}</span>,
        },
        {
            id: 'actions',
            header: '',
            cell: ({ row }) => {
                const t = row.original;
                return (
                    <div className="flex gap-1.5">
                        {can('B3.4.edit') && (
                            <Tooltip delayDuration={0}>
                                <TooltipTrigger asChild>
                                    <Button size="sm" onClick={() => act(t, 'call')}>
                                        <Megaphone className="h-4 w-4" /> Call
                                    </Button>
                                </TooltipTrigger>
                                <TooltipContent>Announce {t.label} for triage</TooltipContent>
                            </Tooltip>
                        )}
                        {can('B4.2.edit') && (
                            <Tooltip delayDuration={0}>
                                <TooltipTrigger asChild>
                                    <Button size="sm" variant="outline" onClick={() => openAssess(t)}>
                                        <Flag className="h-4 w-4" />
                                    </Button>
                                </TooltipTrigger>
                                <TooltipContent>Assess priority — {t.patient?.name}</TooltipContent>
                            </Tooltip>
                        )}
                    </div>
                );
            },
        },
    ];

    const sentColumns = [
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
        { accessorKey: 'done_at', header: 'Sent at' },
        {
            accessorKey: 'next_token',
            header: 'Doctor queue',
            cell: ({ getValue }) => getValue()
                ? <Badge variant="info" className="font-mono">{getValue()}</Badge>
                : '—',
        },
        { accessorKey: 'doctor', header: 'Doctor', cell: ({ getValue }) => getValue() ?? 'Any available' },
    ];

    return (
        <AppLayout
            title="Triage lane"
            description={`${formatDate(new Date())} — ${stats.waiting} waiting · ${stats.in_service} with the nurse · ${stats.done} sent to doctor.`}
            breadcrumbs={[{ label: 'Visits' }, { label: 'Triage lane' }]}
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

            <div className="mb-4 flex items-center justify-between gap-4">
                <div className="grid flex-1 grid-cols-2 gap-4 md:grid-cols-5">
                    <StatCard title="Waiting" value={stats.waiting} icon={Hourglass} />
                    <StatCard title="Called" value={stats.called} icon={BellRing} />
                    <StatCard title="With nurse" value={stats.in_service} icon={Stethoscope} />
                    <StatCard title="No answer" value={stats.no_answer} icon={PhoneOff} />
                    <StatCard title="Sent today" value={stats.done} icon={CheckCircle2} />
                </div>
                {can('B3.4.edit') && (
                    <Button onClick={callNext} disabled={stats.waiting === 0}>
                        <Megaphone className="h-4 w-4" /> Call next
                    </Button>
                )}
            </div>

            <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
                <div className="space-y-6 lg:col-span-2">
                    <Section title="Waiting — for triage">
                        <DataTable
                            columns={waitingColumns}
                            data={waiting}
                            searchPlaceholder="Search token, visit or patient…"
                        />
                    </Section>

                    <Section title={`Sent to doctor today (${sentToday.length})`}>
                        <DataTable
                            columns={sentColumns}
                            data={sentToday}
                            searchPlaceholder="Search patient…"
                            pageSize={5}
                        />
                    </Section>
                </div>

                <div className="space-y-6">
                    <Section title={`With the nurse (${inService.length})`}>
                        {inService.length === 0 && (
                            <p className="text-sm text-muted-foreground">Nobody in triage.</p>
                        )}
                        <div className="space-y-3">
                            {inService.map((t) => (
                                <TokenCard key={t.id} token={t} tone="border-teal-200 bg-teal-50/50">
                                    {can('B4.1.view') && t.visit_id && (
                                        <Button size="sm" variant="outline" asChild>
                                            <Link href={url(`visits/${t.visit_id}/vitals`)}>
                                                <HeartPulse className="h-4 w-4" /> Vitals
                                            </Link>
                                        </Button>
                                    )}
                                    {can('B4.3.view') && t.visit_id && (
                                        <Button size="sm" variant="outline" asChild>
                                            <Link href={url(`visits/${t.visit_id}/notes`)}>
                                                <NotebookPen className="h-4 w-4" /> Notes
                                            </Link>
                                        </Button>
                                    )}
                                    {can('B4.4.view') && t.visit_id && (
                                        <Button size="sm" variant="outline" asChild>
                                            <Link href={url(`visits/${t.visit_id}/procedures`)}>
                                                <Syringe className="h-4 w-4" /> Procedures
                                            </Link>
                                        </Button>
                                    )}
                                    {can('B4.2.edit') && (
                                        <Button size="sm" variant="outline" onClick={() => openAssess(t)}>
                                            <Flag className="h-4 w-4" />
                                            {t.priority ? 'Reassess' : 'Assess'}
                                        </Button>
                                    )}
                                    {can('B3.4.edit') && (
                                        <Button size="sm" onClick={() => {
                                            setSending(t);
                                            sendForm.setData({
                                                doctor_profile_id: t.doctor_profile_id ?? '',
                                                triage_notes: '',
                                            });
                                        }}>
                                            <ArrowRight className="h-4 w-4" /> Send to doctor
                                        </Button>
                                    )}
                                    {can('B3.4.void') && (
                                        <Button size="sm" variant="outline" onClick={() => setLeaving(t)}>
                                            <DoorOpen className="h-4 w-4" /> Patient left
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
                                    {can('B3.4.edit') && (
                                        <>
                                            <Button size="sm" onClick={() => act(t, 'start')}>
                                                <Play className="h-4 w-4" /> Start
                                            </Button>
                                            <Button size="sm" variant="outline" onClick={() => act(t, 'no-answer')}>
                                                <PhoneOff className="h-4 w-4" /> No answer
                                            </Button>
                                            <Tooltip delayDuration={0}>
                                                <TooltipTrigger asChild>
                                                    <Button size="sm" variant="ghost" onClick={() => act(t, 'back-to-waiting')}>
                                                        <Undo2 className="h-4 w-4" />
                                                    </Button>
                                                </TooltipTrigger>
                                                <TooltipContent>Back to waiting</TooltipContent>
                                            </Tooltip>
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
                                    {can('B3.4.edit') && (
                                        <>
                                            <Button size="sm" variant="outline" onClick={() => act(t, 'recall')}>
                                                <RotateCcw className="h-4 w-4" /> Recall
                                            </Button>
                                            <Tooltip delayDuration={0}>
                                                <TooltipTrigger asChild>
                                                    <Button size="sm" variant="ghost" onClick={() => act(t, 'back-to-waiting')}>
                                                        <Undo2 className="h-4 w-4" />
                                                    </Button>
                                                </TooltipTrigger>
                                                <TooltipContent>Back to waiting</TooltipContent>
                                            </Tooltip>
                                        </>
                                    )}
                                </TokenCard>
                            ))}
                        </div>
                    </Section>
                </div>
            </div>

            {/* Send to doctor — the routing decision + handoff note. */}
            <Dialog open={Boolean(sending)} onOpenChange={(open) => !open && setSending(null)}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Send {sending?.label} to the doctor</DialogTitle>
                        <DialogDescription>
                            {sending?.patient?.name} — the visit joins the doctor's queue and a
                            consultation token is issued.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-4">
                        <FormField label="Send to" error={sendForm.errors.doctor_profile_id}
                            hint="Any available — the first free doctor picks it up.">
                            <select
                                className={selectClass}
                                value={sendForm.data.doctor_profile_id}
                                onChange={(e) => sendForm.setData('doctor_profile_id', e.target.value)}
                            >
                                <option value="">Any available (OPD pool)</option>
                                {doctorOptions.map((d) => (
                                    <option key={d.id} value={d.id}>{d.name}</option>
                                ))}
                            </select>
                        </FormField>
                        <FormField label="Routing note" error={sendForm.errors.triage_notes}>
                            <Textarea
                                value={sendForm.data.triage_notes}
                                onChange={(e) => sendForm.setData('triage_notes', e.target.value)}
                                placeholder="Optional — e.g. chest pain, urgent"
                                rows={2}
                            />
                        </FormField>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setSending(null)}>Close</Button>
                        <Button disabled={sendForm.processing} onClick={submitSend}>
                            <ArrowRight className="h-4 w-4" /> Send to doctor
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* B4.2 — priority assessment: reorders the queue, never
                gates a move. Reassessment overwrites (audited old→new). */}
            <Dialog open={Boolean(assessing)} onOpenChange={(open) => !open && setAssessing(null)}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            {assessing?.priority ? 'Reassess' : 'Assess'} {assessing?.patient?.name}
                        </DialogTitle>
                        <DialogDescription>
                            {assessing?.visit_number} — emergencies jump the queue ahead of everyone
                            waiting, then urgent, then routine.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-4">
                        <FormField label="Priority" required error={assessForm.errors.priority}>
                            <select
                                className={selectClass}
                                value={assessForm.data.priority}
                                onChange={(e) => assessForm.setData('priority', e.target.value)}
                            >
                                <option value="routine">Routine — normal queue order</option>
                                <option value="urgent">Urgent — ahead of routine</option>
                                <option value="emergency">Emergency — called first</option>
                            </select>
                        </FormField>
                        <FormField label="Clinical reason" error={assessForm.errors.priority_note}>
                            <Textarea
                                value={assessForm.data.priority_note}
                                onChange={(e) => assessForm.setData('priority_note', e.target.value)}
                                placeholder="Optional — e.g. SpO₂ 89%, chest pain, limp child"
                                rows={2}
                            />
                        </FormField>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setAssessing(null)}>Close</Button>
                        <Button disabled={assessForm.processing} onClick={submitAssess}>
                            <Flag className="h-4 w-4" /> Save assessment
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Patient left — reason required (U-2), never a delete (D-7). */}
            <Dialog open={Boolean(leaving)} onOpenChange={(open) => !open && setLeaving(null)}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>{leaving?.patient?.name} left?</DialogTitle>
                        <DialogDescription>
                            {leaving?.visit_number} is cancelled and its queue token closes. The record
                            stays in history — required reason.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Reason" required error={leftForm.errors.reason}>
                        <Textarea
                            value={leftForm.data.reason}
                            onChange={(e) => leftForm.setData('reason', e.target.value)}
                            placeholder="e.g. Left without being seen"
                            rows={3}
                        />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setLeaving(null)}>Close</Button>
                        <Button variant="destructive" disabled={!leftForm.data.reason.trim() || leftForm.processing}
                            onClick={submitLeft}>
                            Cancel visit
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
