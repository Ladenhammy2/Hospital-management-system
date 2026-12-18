import { useState } from 'react';
import { router, useForm, usePage } from '@inertiajs/react';
import {
    ArrowDownLeft, ArrowUpRight, Ban, CheckCircle2, CirclePlus,
    Send, XCircle,
} from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { PatientSearch } from '@/src/components/medical/patient';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs';
import { FormField } from '@/src/components/ui/forms';
import { Input, Textarea } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDate } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const selectClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-sm transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50';

const STATUS_VARIANTS = {
    draft: 'secondary', sent: 'info', accepted: 'default',
    rejected: 'destructive', completed: 'success', cancelled: 'outline',
};
const URGENCY_VARIANTS = { routine: 'secondary', urgent: 'warning', emergency: 'destructive' };

function Stat({ label, value, tone }) {
    return (
        <div className={cn('rounded-lg border bg-white px-5 py-4 shadow-sm', tone)}>
            <div className="text-2xl font-bold">{value}</div>
            <div className="text-xs uppercase tracking-wide text-muted-foreground">{label}</div>
        </div>
    );
}

/** B3.6 — the referral registry: who we sent out, who arrived sent to
 *  us, and what came back. The letter itself is B5.10 — this is the
 *  tracking record with a D-9 status workflow. */
export default function Referrals({ rows, stats, direction, referrerOptions, specialtyOptions, urgencies }) {
    const { flash } = usePage().props;
    const { can } = usePermissions();

    const [creating, setCreating] = useState(false);
    const [results, setResults] = useState([]);
    const [patient, setPatient] = useState(null);
    const [openVisits, setOpenVisits] = useState([]);
    const [otherFacility, setOtherFacility] = useState(false);
    const [responding, setResponding] = useState(null); // {referral, action}
    const [cancelling, setCancelling] = useState(null);

    const create = useForm({
        direction: 'out', patient_id: '', visit_id: '',
        referrer_id: '', facility_name: '', specialty_id: '',
        urgency: 'routine', reason: '', clinical_summary: '',
    });
    const noteForm = useForm({ note: '' });
    const cancelForm = useForm({ reason: '' });

    const searchPatients = async (q) => {
        const res = await fetch(url(`visits/referrals/search?q=${encodeURIComponent(q)}`));
        const json = await res.json();
        setResults(json.rows ?? []);
    };

    const pickPatient = async (p) => {
        setPatient(p);
        setResults([]);
        create.setData('patient_id', p.id);
        create.setData('visit_id', '');
        const res = await fetch(url(`visits/referrals/open-visits?patient=${p.id}`));
        const json = await res.json();
        setOpenVisits(json.rows ?? []);
    };

    const submitCreate = (e) => {
        e.preventDefault();
        create.post(url('visits/referrals'), {
            preserveScroll: true,
            onSuccess: () => {
                setCreating(false); setPatient(null); setOpenVisits([]);
                setOtherFacility(false); create.reset();
            },
        });
    };

    const submitResponse = () =>
        noteForm.post(url(`visits/referrals/${responding.referral.id}/${responding.action}`), {
            preserveScroll: true,
            onSuccess: () => { setResponding(null); noteForm.reset(); },
        });

    const submitCancel = () =>
        cancelForm.patch(url(`visits/referrals/${cancelling.id}/cancel`), {
            preserveScroll: true,
            onSuccess: () => { setCancelling(null); cancelForm.reset(); },
        });

    const setDirection = (d) =>
        router.get(url('visits/referrals'), d === 'all' ? {} : { direction: d }, { preserveState: false });

    const rowActions = (r) => {
        const act = (label, action, Icon) => (
            <Button key={action} variant="ghost" size="sm"
                onClick={() => setResponding({ referral: r, action })}>
                <Icon className="h-3.5 w-3.5" /> {label}
            </Button>
        );
        return (
            <div className="flex flex-wrap items-center gap-1">
                {r.status === 'draft' && can('B3.6.edit') && (
                    <Button variant="ghost" size="sm"
                        onClick={() => router.post(url(`visits/referrals/${r.id}/send`), {}, { preserveScroll: true })}>
                        <Send className="h-3.5 w-3.5" /> Send
                    </Button>
                )}
                {['sent', 'accepted'].includes(r.status) && can('B3.6.edit') && act('Complete', 'complete', CheckCircle2)}
                {r.status === 'sent' && can('B3.6.edit') && act('Accept', 'accept', CheckCircle2)}
                {r.status === 'sent' && can('B3.6.edit') && act('Reject', 'reject', XCircle)}
                {!['rejected', 'completed', 'cancelled'].includes(r.status) && can('B3.6.void') && (
                    <Button variant="ghost" size="sm" className="text-destructive"
                        onClick={() => setCancelling(r)}>
                        <Ban className="h-3.5 w-3.5" /> Cancel
                    </Button>
                )}
            </div>
        );
    };

    const columns = [
        {
            accessorKey: 'referral_number', header: 'Referral',
            cell: ({ row }) => (
                <span className="font-mono text-xs font-semibold">{row.original.referral_number}</span>
            ),
        },
        {
            accessorKey: 'direction', header: 'Dir',
            cell: ({ row }) => row.original.direction === 'out'
                ? <Badge variant="info"><ArrowUpRight className="mr-1 h-3 w-3" />Out</Badge>
                : <Badge variant="secondary"><ArrowDownLeft className="mr-1 h-3 w-3" />In</Badge>,
        },
        {
            accessorKey: 'patient', header: 'Patient',
            cell: ({ row }) => (
                <div>
                    <div className="font-medium">{row.original.patient}</div>
                    <div className="text-xs text-muted-foreground">{row.original.mrn}</div>
                </div>
            ),
        },
        {
            accessorKey: 'facility', header: 'Facility',
            cell: ({ row }) => row.original.facility,
        },
        {
            accessorKey: 'specialty', header: 'Specialty',
            cell: ({ row }) => row.original.specialty ?? <span className="text-muted-foreground">—</span>,
        },
        {
            accessorKey: 'urgency', header: 'Urgency',
            cell: ({ row }) => (
                <Badge variant={URGENCY_VARIANTS[row.original.urgency] ?? 'secondary'}>
                    {row.original.urgency}
                </Badge>
            ),
        },
        {
            accessorKey: 'reason', header: 'Reason',
            cell: ({ row }) => (
                <span className="line-clamp-2 max-w-52 text-xs text-muted-foreground">
                    {row.original.reason}
                </span>
            ),
        },
        {
            accessorKey: 'status', header: 'Status',
            cell: ({ row }) => {
                const r = row.original;
                return (
                    <div>
                        <Badge variant={STATUS_VARIANTS[r.status] ?? 'secondary'}>
                            {r.status.replace('_', ' ')}
                        </Badge>
                        {(r.response_note || r.cancellation_reason) && (
                            <div className="mt-0.5 max-w-44 truncate text-[11px] text-muted-foreground"
                                title={r.cancellation_reason ?? r.response_note}>
                                {r.cancellation_reason ?? r.response_note}
                            </div>
                        )}
                    </div>
                );
            },
        },
        {
            accessorKey: 'created_at', header: 'Logged',
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-xs">{formatDate(row.original.created_at)}</span>
            ),
        },
        { id: 'actions', header: '', cell: ({ row }) => rowActions(row.original) },
    ];

    const facilityLabel = create.data.direction === 'out'
        ? 'Destination facility' : 'Referring facility';

    return (
        <AppLayout
            title="Referrals"
            description="Patients sent elsewhere or received from elsewhere — and what came back."
            breadcrumbs={[{ label: 'Visits' }, { label: 'Referrals' }]}
            actions={can('B3.6.create') && (
                <Button onClick={() => setCreating(true)}>
                    <CirclePlus className="h-4 w-4" /> New referral
                </Button>
            )}
        >
            {flash?.success && (
                <div className="mb-4 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-2 text-sm text-emerald-800">
                    {flash.success}
                </div>
            )}

            <div className="mb-6 grid grid-cols-2 gap-4 lg:grid-cols-4">
                <Stat label="Outgoing today" value={stats.out_today} />
                <Stat label="Incoming today" value={stats.in_today} />
                <Stat label="Awaiting response" value={stats.awaiting} />
                <Stat label="Drafts" value={stats.drafts} />
            </div>

            <div className="mb-4 flex gap-1">
                {[['all', 'All'], ['out', 'Outgoing'], ['in', 'Incoming']].map(([key, label]) => (
                    <button key={key} onClick={() => setDirection(key)}
                        className={cn(
                            'rounded-md px-4 py-1.5 text-sm font-medium transition-colors',
                            (direction ?? 'all') === key
                                ? 'bg-[#0d4f43] text-white'
                                : 'bg-white text-muted-foreground hover:bg-muted',
                        )}>
                        {label}
                    </button>
                ))}
            </div>

            <Section>
                <DataTable
                    columns={columns}
                    data={rows}
                    searchPlaceholder="Search number, patient, facility…"
                />
            </Section>

            {/* New referral */}
            <Dialog open={creating} onOpenChange={setCreating}>
                <DialogContent className="max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>New referral</DialogTitle>
                        <DialogDescription>
                            Track a patient sent to another facility — or one who arrived with a letter.
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submitCreate} className="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <FormField label="Direction" required error={create.errors.direction}>
                            <div className="flex gap-2">
                                {[['out', 'Referral out'], ['in', 'Referral in']].map(([v, label]) => (
                                    <button type="button" key={v}
                                        onClick={() => create.setData('direction', v)}
                                        className={cn(
                                            'flex-1 rounded-md border px-3 py-2 text-sm font-medium transition-colors',
                                            create.data.direction === v
                                                ? 'border-[#0d4f43] bg-[#0d4f43]/5 text-[#0d4f43]'
                                                : 'text-muted-foreground hover:bg-muted',
                                        )}>
                                        {label}
                                    </button>
                                ))}
                            </div>
                        </FormField>

                        <FormField label="Urgency" required error={create.errors.urgency}>
                            <select className={selectClass} value={create.data.urgency}
                                onChange={(e) => create.setData('urgency', e.target.value)}>
                                {urgencies.map((u) => (
                                    <option key={u} value={u}>{u}</option>
                                ))}
                            </select>
                        </FormField>

                        <FormField label="Patient" required error={create.errors.patient_id}
                            className="md:col-span-2"
                            hint="Search by name, MRN or phone — this facility only.">
                            <div className="space-y-2">
                                <PatientSearch results={results} onSearch={searchPatients} onSelect={pickPatient} />
                                {patient && (
                                    <div className="flex items-center gap-2 rounded-md border bg-muted/40 px-3 py-2 text-sm">
                                        <span className="font-medium">{patient.name}</span>
                                        <Badge variant="outline">{patient.mrn}</Badge>
                                        <button type="button"
                                            className="ml-auto text-xs text-muted-foreground underline"
                                            onClick={() => { setPatient(null); setOpenVisits([]); create.setData('patient_id', ''); create.setData('visit_id', ''); }}>
                                            change
                                        </button>
                                    </div>
                                )}
                            </div>
                        </FormField>

                        <FormField
                            label={create.data.direction === 'out' ? 'Visit (decision made in)' : 'Visit (the encounter it produced)'}
                            error={create.errors.visit_id}
                            hint={patient ? (openVisits.length ? 'Open visits for this patient.' : 'No open visits — link optional.') : 'Pick a patient first.'}
                        >
                            <select className={selectClass} value={create.data.visit_id}
                                disabled={!patient || openVisits.length === 0}
                                onChange={(e) => create.setData('visit_id', e.target.value)}>
                                <option value="">— none</option>
                                {openVisits.map((v) => (
                                    <option key={v.id} value={v.id}>
                                        {v.visit_number} ({v.status.replace('_', ' ')})
                                    </option>
                                ))}
                            </select>
                        </FormField>

                        <FormField label="Specialty" error={create.errors.specialty_id}>
                            <select className={selectClass} value={create.data.specialty_id}
                                onChange={(e) => create.setData('specialty_id', e.target.value)}>
                                <option value="">—</option>
                                {specialtyOptions.map((s) => (
                                    <option key={s.id} value={s.id}>{s.name}</option>
                                ))}
                            </select>
                        </FormField>

                        <FormField label={facilityLabel} required={!create.data.facility_name}
                            error={create.errors.referrer_id}>
                            <select className={selectClass} value={create.data.referrer_id}
                                disabled={otherFacility}
                                onChange={(e) => create.setData('referrer_id', e.target.value)}>
                                <option value="">— pick from the master</option>
                                {referrerOptions.map((r) => (
                                    <option key={r.id} value={r.id}>
                                        {r.name}{r.type === 'doctor' ? ' (doctor)' : ''}
                                    </option>
                                ))}
                            </select>
                        </FormField>

                        <FormField label="…or type a facility" error={create.errors.facility_name}
                            required={!create.data.referrer_id}>
                            <div className="space-y-1.5">
                                <label className="flex items-center gap-2 text-xs text-muted-foreground">
                                    <input type="checkbox" checked={otherFacility}
                                        onChange={(e) => {
                                            setOtherFacility(e.target.checked);
                                            if (e.target.checked) create.setData('referrer_id', '');
                                            else create.setData('facility_name', '');
                                        }} />
                                    Not in the master — type the name
                                </label>
                                {otherFacility && (
                                    <Input value={create.data.facility_name}
                                        onChange={(e) => create.setData('facility_name', e.target.value)}
                                        placeholder="e.g. Muhimbili National Hospital" />
                                )}
                            </div>
                        </FormField>

                        <FormField label="Reason" required error={create.errors.reason} className="md:col-span-2">
                            <Input value={create.data.reason}
                                onChange={(e) => create.setData('reason', e.target.value)}
                                placeholder="e.g. Suspected fracture needs orthopaedic review" />
                        </FormField>

                        <FormField label="Clinical summary" error={create.errors.clinical_summary} className="md:col-span-2">
                            <Textarea rows={3} value={create.data.clinical_summary}
                                onChange={(e) => create.setData('clinical_summary', e.target.value)}
                                placeholder="Optional — findings the receiving facility should know" />
                        </FormField>

                        <DialogFooter className="md:col-span-2">
                            <Button type="button" variant="outline" onClick={() => setCreating(false)}>
                                Close
                            </Button>
                            <Button type="submit"
                                disabled={create.processing || !create.data.patient_id
                                    || (!create.data.referrer_id && !create.data.facility_name)
                                    || !create.data.reason}>
                                {create.data.direction === 'out' ? <ArrowUpRight className="h-4 w-4" /> : <ArrowDownLeft className="h-4 w-4" />}
                                Record referral
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Accept / reject / complete — optional response note */}
            <Dialog open={!!responding} onOpenChange={() => setResponding(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {responding?.action === 'reject' ? 'Reject' : responding?.action === 'accept' ? 'Accept' : 'Complete'}
                            {' '}{responding?.referral.referral_number}
                        </DialogTitle>
                        <DialogDescription>
                            {responding?.referral.direction === 'out'
                                ? 'The answer (or outcome) from the receiving facility.'
                                : 'The outcome for this incoming referral.'}
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Note" hint="Optional — e.g. 'seen 18/12, stable' or their rejection reason.">
                        <Textarea rows={2} value={noteForm.data.note}
                            onChange={(e) => noteForm.setData('note', e.target.value)} />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setResponding(null)}>Back</Button>
                        <Button onClick={submitResponse} disabled={noteForm.processing}
                            variant={responding?.action === 'reject' ? 'destructive' : 'default'}>
                            Confirm
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Cancel — reason required */}
            <Dialog open={!!cancelling} onOpenChange={() => setCancelling(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Cancel {cancelling?.referral_number}</DialogTitle>
                        <DialogDescription>
                            The record stays in the register — only its status changes.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Reason" required error={cancelForm.errors.reason}>
                        <Textarea rows={2} value={cancelForm.data.reason}
                            onChange={(e) => cancelForm.setData('reason', e.target.value)} />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setCancelling(null)}>Back</Button>
                        <Button variant="destructive" onClick={submitCancel}
                            disabled={cancelForm.processing || !cancelForm.data.reason.trim()}>
                            Cancel referral
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
